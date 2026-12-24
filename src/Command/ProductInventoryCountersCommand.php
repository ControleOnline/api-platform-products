<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Inventory\InventoryCountersService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Recomputes the order counters of the stocks (sales, purchases, transit) from the open orders
 * (api-platform-products#84). Idempotent; --dry-run shows what would change.
 *
 *   products:inventory:counters --domain=erp.example.com --company=1 --dry-run
 */
#[AsCommand(name: 'products:inventory:counters', description: '[products:inventory:counters] Recalcula vendas, pedidos (compras) e trânsito de cada estoque pelos pedidos em aberto (com --dry-run).')]
class ProductInventoryCountersCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly InventoryCountersService $counters,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:inventory:counters');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (padrão: todas as empresas com estoque)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que mudaria');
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
        $company = $this->input->getOption('company');
        $dryRun = (bool) $this->input->getOption('dry-run');
        $companies = $company !== null && $company !== '' ? [(int) $company] : $this->counters->companies();
        $result = [];
        foreach ($companies as $companyId) {
            $summary = $this->counters->refresh($companyId, $dryRun);
            $summary['changes'] = array_slice($summary['changes'], 0, 50);
            $result[$companyId] = $summary;
        }
        $this->output->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return Command::SUCCESS;
    }
}
