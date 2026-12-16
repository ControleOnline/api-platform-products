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
 * Estimated purchases (cost = % of the sale) until the real costs arrive (ControleOnline/api-platform-products#32).
 *
 * Always with --domain=<tenant domain>.
 *
 *   products:estimated-costs --company=1 --pct=50 --app=MercadoLivre   generate / rebuild
 *   products:estimated-costs --company=1 --export=/tmp/custos.csv      template sku;custo;... to fill in
 *   products:estimated-costs --company=1 --apply-csv=/tmp/custos.csv   real costs (sku;custo) and rebuild
 *   products:estimated-costs --company=1 --purge                       remove every estimated purchase
 */
#[AsCommand(name: 'products:estimated-costs', description: 'Compras estimadas (custo = % da venda) e troca pelos preços reais via CSV sku;custo.')]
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
            ->addOption('pct', null, InputOption::VALUE_REQUIRED, 'Percentual do preço de venda usado como custo (padrão: o último usado, ou 50)')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Só vendas deste canal (ex.: MercadoLivre); "all" para todos')
            ->addOption('apply-csv', null, InputOption::VALUE_REQUIRED, 'CSV sku;custo com os preços reais')
            ->addOption('export', null, InputOption::VALUE_REQUIRED, 'Grava a planilha modelo (sku;custo;...) neste arquivo')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Remove todas as compras estimadas')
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

        $dryRun = (bool) $input->getOption('dry-run');
        if ($path = $input->getOption('apply-csv')) {
            $content = @file_get_contents((string) $path);
            if ($content === false) {
                $output->writeln('<error>Não consegui ler ' . $path . '</error>');
                return Command::FAILURE;
            }
            $result = $this->service->applyRealCosts($company, ProductEstimatedCostService::parseCsv($content), $dryRun);
            $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $app = $input->getOption('app');
        $pct = $input->getOption('pct');
        $result = $this->service->generate(
            $company,
            $pct !== null ? (float) str_replace(',', '.', (string) $pct) : null,
            $app === null ? null : ($app === 'all' ? '' : (string) $app),
            $dryRun
        );
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
