<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Inventory\InventoryMergePlanner;
use ControleOnline\Service\Inventory\InventoryMergeService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Merges one warehouse into another and optionally deletes the source (api-platform-products#65).
 *
 *   products:inventory:merge --domain=<t> --company=1 --from=19 --into=18 [--quantities=sum|keep] [--minmax=from|into]
 *       [--config-key=mercado-livre-stock-inventories]... [--delete-source] [--dry-run]
 *   products:inventory:merge --domain=<t> --restore=var/backups/products-inventory-merge-....json [--dry-run]
 */
#[AsCommand(name: 'products:inventory:merge', description: 'Unifica um depósito em outro (saldos, mín/máx, referências e configs), com backup, reversão e exclusão opcional do depósito de origem.')]
class ProductInventoryMergeCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly InventoryMergeService $mergeService,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:inventory:merge');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) dona dos dois depósitos')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Depósito de origem (sai)')
            ->addOption('into', null, InputOption::VALUE_REQUIRED, 'Depósito de destino (fica)')
            ->addOption('quantities', null, InputOption::VALUE_REQUIRED, 'sum = soma os saldos; keep = mantém o destino (origem é cópia do mesmo estoque físico)', InventoryMergePlanner::QUANTITIES_SUM)
            ->addOption('minmax', null, InputOption::VALUE_REQUIRED, 'from = mín/máx da origem quando houver; into = mantém o destino', InventoryMergePlanner::MINMAX_FROM)
            ->addOption('config-key', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Config JSON da empresa cujos ids da origem viram o destino (repetível)')
            ->addOption('delete-source', null, InputOption::VALUE_NONE, 'Apaga o depósito de origem se ficar sem linhas e sem referências')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Desfaz a unificação a partir do backup deste comando')
            ->addOption('backup-dir', null, InputOption::VALUE_REQUIRED, 'Pasta do backup JSON (padrão: var/backups)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria');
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
        $input = $this->input;
        $output = $this->output;
        $dryRun = (bool) $input->getOption('dry-run');
        try {
            if ($file = $input->getOption('restore')) {
                $result = $this->mergeService->restore((string) $file, $dryRun);
            } else {
                $company = (int) $input->getOption('company');
                $from = (int) $input->getOption('from');
                $into = (int) $input->getOption('into');
                if ($company < 1 || $from < 1 || $into < 1) {
                    $output->writeln('<error>Informe --company, --from e --into.</error>');
                    return Command::INVALID;
                }
                $result = $this->mergeService->merge(
                    $company,
                    $from,
                    $into,
                    (string) $input->getOption('quantities'),
                    (string) $input->getOption('minmax'),
                    array_map('strval', (array) $input->getOption('config-key')),
                    (bool) $input->getOption('delete-source'),
                    $dryRun,
                    $input->getOption('backup-dir') ? (string) $input->getOption('backup-dir') : getcwd() . '/var/backups',
                );
            }
        } catch (\InvalidArgumentException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return Command::INVALID;
        }
        $output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
