<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Inventory\InventoryCountersService;
use ControleOnline\Service\Inventory\StockMovementService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Reprocesses the stock balance movement of closed / canceled orders (api-platform-products#87). Idempotent per order
 * item; --dry-run shows what would move. History needs an explicit scope (--since or --order): every old closed
 * order that never moved the balance moves it when applied.
 *
 *   products:inventory:movements --domain=erp.example.com --company=1 --since=2026-12-01 --dry-run
 *   products:inventory:movements --domain=erp.example.com --order=74569,74570
 */
#[AsCommand(name: 'products:inventory:movements', description: '[products:inventory:movements] Move o saldo (disponível) pelos pedidos fechados/cancelados que ainda não moveram: compra, venda fora do ML, perda e transferência (com --dry-run).')]
class ProductInventoryMovementsCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly StockMovementService $movements,
        private readonly InventoryCountersService $counters,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:inventory:movements');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (padrão: todas as empresas com estoque)')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Pedidos com data a partir de YYYY-MM-DD, ou "all" para todo o histórico')
            ->addOption('order', null, InputOption::VALUE_REQUIRED, 'IDs de pedidos separados por vírgula')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que moveria');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }
        $since = trim((string) $input->getOption('since'));
        $orders = trim((string) $input->getOption('order'));
        if ($orders === '' && $since === '') {
            $output->writeln('<error>Informe --order=<ids> ou --since=<YYYY-MM-DD|all>.</error>');
            return Command::INVALID;
        }
        if ($since !== '' && $since !== 'all' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
            $output->writeln('<error>--since deve ser YYYY-MM-DD ou "all".</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        $dryRun = (bool) $this->input->getOption('dry-run');
        $orders = trim((string) $this->input->getOption('order'));
        if ($orders !== '') {
            $result = $this->limit($this->movements->applyOrders(explode(',', $orders), $dryRun));
        } else {
            $since = (string) $this->input->getOption('since');
            $since = $since === 'all' ? null : $since;
            $company = $this->input->getOption('company');
            $companies = $company !== null && $company !== '' ? [(int) $company] : $this->counters->companies();
            $result = [];
            foreach ($companies as $companyId) {
                $result[$companyId] = $this->limit($this->movements->applyCompany($companyId, $since, $dryRun));
            }
        }
        $this->output->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $summary @return array<string, mixed> */
    private function limit(array $summary): array
    {
        $summary['changes'] = array_slice($summary['changes'], 0, 50);

        return $summary;
    }
}
