<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductEstimatedCostService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Real product costs in bulk and cleanup of the legacy estimated purchases (ControleOnline/api-platform-products#32).
 *
 * Always with --domain=<tenant domain>.
 *
 *   products:estimated-costs --company=1 --export=/tmp/custos.csv      template sku;custo;... to fill in
 *   products:estimated-costs --company=1 --apply-csv=/tmp/custos.csv   real costs (sku;custo)
 *   products:estimated-costs --company=1 --purge                       remove every legacy estimated purchase
 */
#[AsCommand(name: 'products:estimated-costs', description: 'Custos reais dos produtos via CSV sku;custo e remoção das compras estimadas antigas.')]
class ProductEstimatedCostsCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly ProductEstimatedCostService $service,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:estimated-costs');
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
            ->addOption('apply-csv', null, InputOption::VALUE_REQUIRED, 'CSV sku;custo com os preços reais')
            ->addOption('export', null, InputOption::VALUE_REQUIRED, 'Grava a planilha modelo (sku;custo;...) neste arquivo')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Remove todas as compras estimadas antigas')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria');
    }

    private function handle(InputInterface $input, OutputInterface $output): int
    {
        $company = (int) $input->getOption('company');
        if ($company <= 0) {
            $output->writeln('<error>Informe --company.</error>');
            return Command::INVALID;
        }

        if ($input->getOption('purge')) {
            $output->writeln(sprintf('Compras estimadas removidas: %d', $this->service->purge($company)));
            return Command::SUCCESS;
        }

        if ($path = $input->getOption('export')) {
            file_put_contents((string) $path, $this->service->exportTemplate($company));
            $output->writeln('Planilha gravada em ' . $path);
            return Command::SUCCESS;
        }

        $path = $input->getOption('apply-csv');
        if (!$path) {
            $output->writeln('<error>Informe --export, --apply-csv ou --purge.</error>');
            return Command::INVALID;
        }
        $content = @file_get_contents((string) $path);
        if ($content === false) {
            $output->writeln('<error>Não consegui ler ' . $path . '</error>');
            return Command::FAILURE;
        }
        $result = $this->service->applyRealCosts($company, ProductEstimatedCostService::parseCsv($content), (bool) $input->getOption('dry-run'));
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
