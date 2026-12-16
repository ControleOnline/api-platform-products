<?php

namespace ControleOnline\Command;

use ControleOnline\Service\AutoManage\CostEstimatePlanner;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductCostEstimateService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Estimated product cost = ratio × current sale price, while the real costs do not arrive (api-platform-products#48).
 *
 *   products:cost:estimate --domain=<tenant> --company=1 --ratio=0.5 --dry-run        preview
 *   products:cost:estimate --domain=<tenant> --company=1 --ratio=0.5 --enable-auto    apply (backup + transaction)
 *                                                                                      and refresh it every day
 *   products:cost:estimate --domain=<tenant> --restore=var/backups/products-cost-estimate-....json
 *
 * --only-missing: only products without any cost (existing estimates are not refreshed). Real costs are never
 * overwritten.
 */
#[AsCommand(name: 'products:cost:estimate', description: 'Custo estimado do produto (razão × preço de venda) enquanto não há custo real.')]
class ProductCostEstimateCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly ProductCostEstimateService $service,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:cost:estimate');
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
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('ratio', null, InputOption::VALUE_REQUIRED, 'Razão do preço de venda usada como custo (0.5 = 50%; padrão: a configurada, ou 0.5)')
            ->addOption('only-missing', null, InputOption::VALUE_NONE, 'Só produtos sem nenhum custo (não atualiza estimativas existentes)')
            ->addOption('enable-auto', null, InputOption::VALUE_NONE, 'Grava a razão e liga a atualização diária pela rotina products_auto_manage')
            ->addOption('backup-dir', null, InputOption::VALUE_REQUIRED, 'Pasta do backup JSON (padrão: var/backups)')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Restaura os custos de um backup gerado por este comando')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Saída completa em JSON');
    }

    private function handle(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        if ($file = $input->getOption('restore')) {
            $output->writeln(json_encode($this->service->restore((string) $file, $dryRun), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $company = (int) $input->getOption('company');
        if ($company <= 0) {
            $output->writeln('<error>Informe --company.</error>');
            return Command::INVALID;
        }
        $ratio = null;
        if ($input->getOption('ratio') !== null) {
            $ratio = CostEstimatePlanner::normalizeRatio($input->getOption('ratio'));
            if ($ratio === null) {
                $output->writeln('<error>--ratio inválido: use um valor entre 0 e 1 (ex.: 0.5).</error>');
                return Command::INVALID;
            }
        }
        $backupDir = (string) ($input->getOption('backup-dir') ?: getcwd() . '/var/backups');

        $result = $this->service->estimate($company, $ratio, (bool) $input->getOption('only-missing'), $dryRun, $backupDir, (bool) $input->getOption('enable-auto'));
        if ($input->getOption('json')) {
            $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $items = $result['items'];
        unset($result['items']);
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $output->writeln('id;sku;acao;motivo;preco_produto;preco_ml;custo_anterior;custo_novo;estimado;origem');
        foreach ($items as $row) {
            $output->writeln(implode(';', [
                $row['product_id'],
                $row['sku'],
                $row['action'],
                $row['reason'],
                self::money($row['price']),
                self::money($row['ml_price']),
                self::money($row['previous_cost']),
                self::money($row['cost']),
                $row['estimated'] ? 'sim' : 'não',
                (string) $row['source'],
            ]));
        }

        return Command::SUCCESS;
    }

    private static function money(mixed $value): string
    {
        return $value === null ? '' : number_format((float) $value, 2, ',', '');
    }
}
