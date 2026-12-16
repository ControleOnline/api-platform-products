<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductAutoManageRoutine;
use ControleOnline\Service\ProductAutoManageService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Runs the products_auto_manage routine now for one tenant (api-platform-products#48), the same steps as the daily
 * maintenance routine: estimated cost refresh (when on), stock/price ranges and purchase drafts.
 *
 *   products:auto-manage:run --domain=<tenant> --company=1 --suggestion       read only: grouped purchase suggestion
 *   products:auto-manage:run --domain=<tenant> --company=1 --force-purchase   run, building the drafts even if not due
 */
#[AsCommand(name: 'products:auto-manage:run', description: 'Roda a auto gestão de estoque/compras agora (mesmos passos da rotina products_auto_manage).')]
class ProductAutoManageCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly ProductAutoManageRoutine $routine,
        private readonly ProductAutoManageService $autoManageService,
        private readonly EntityManagerInterface $manager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:auto-manage:run');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        return $this->handle($this->input, $this->output);
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (padrão: todas as empresas com estoque)')
            ->addOption('force-purchase', null, InputOption::VALUE_NONE, 'Gera/atualiza os rascunhos de compra mesmo fora da periodicidade')
            ->addOption('no-price-push', null, InputOption::VALUE_NONE, 'Grava as faixas de preço sem enviar agora ao marketplace')
            ->addOption('suggestion', null, InputOption::VALUE_NONE, 'Só leitura: mostra a sugestão de compra agrupada, sem gravar nada')
            ->addOption('period', null, InputOption::VALUE_REQUIRED, 'Período da sugestão: week | month', 'month');
    }

    private function handle(InputInterface $input, OutputInterface $output): int
    {
        $companies = [];
        if ($input->getOption('company')) {
            $company = $this->manager->getRepository(People::class)->find((int) $input->getOption('company'));
            if (!$company instanceof People) {
                $output->writeln('<error>Empresa não encontrada.</error>');
                return Command::INVALID;
            }
            $companies[] = $company;
        } else {
            $companies = $this->autoManageService->getManagedCompanies();
        }

        $summary = [];
        foreach ($companies as $company) {
            if ($input->getOption('suggestion')) {
                $suggestion = $this->autoManageService->getPurchasingSuggestion($company, (string) $input->getOption('period'), null, null, true);
                $summary[(string) $company->getId()] = array_map(static fn(array $group): array => [
                    'supplier' => $group['supplier_name'],
                    'items' => count($group['rows']),
                    'units' => array_sum(array_column($group['rows'], 'needed')),
                    'value' => round(array_sum(array_map(static fn(array $r): float => (float) ($r['unit_cost'] ?? 0) * (float) $r['needed'], $group['rows'])), 2),
                    'estimated_items' => count(array_filter($group['rows'], static fn(array $r): bool => (bool) $r['cost_estimated'])),
                    'without_cost' => count(array_filter($group['rows'], static fn(array $r): bool => $r['unit_cost'] === null)),
                    'total_profit' => $group['total_profit'],
                    'rows' => array_map(static fn(array $r): string => sprintf(
                        '%s | %s | qtd %s | custo %s%s | lucro %s | vendidos %s',
                        $r['product_id'],
                        $r['sku'],
                        $r['needed'],
                        $r['unit_cost'] === null ? '-' : number_format((float) $r['unit_cost'], 2, ',', ''),
                        $r['cost_estimated'] ? ' (est.)' : '',
                        number_format((float) ($r['total_profit'] ?? 0), 2, ',', ''),
                        $r['sold_quantity']
                    ), $group['rows']),
                ], $suggestion['groups']);
                continue;
            }
            $summary[(string) $company->getId()] = $this->routine->runCompany($company, (bool) $input->getOption('force-purchase'), !$input->getOption('no-price-push'));
        }

        $output->writeln(json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
