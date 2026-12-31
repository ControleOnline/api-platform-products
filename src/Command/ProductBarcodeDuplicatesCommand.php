<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductBarcodeRule;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Barcodes used by more than one product of the same company, for cleanup (app-community#2343).
 *
 *   products:barcodes:duplicates --domain=<t>          list only, changes nothing
 *   products:barcodes:duplicates --domain=<t> --lock   also (re)applies the database lock; the unique index is only
 *                                                      created when no duplicates remain
 */
#[AsCommand(name: 'products:barcodes:duplicates', description: 'Lista códigos de barras repetidos em produtos da mesma empresa (--lock aplica a trava no banco).')]
class ProductBarcodeDuplicatesCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $manager,
        private readonly ProductBarcodeRule $rule,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:barcodes:duplicates');
    }

    protected function configure(): void
    {
        $this->addOption('lock', null, InputOption::VALUE_NONE, 'Aplica/reaplica a trava no banco');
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
        $db = $this->manager->getConnection();
        $report = $this->input->getOption('lock') ? $this->rule->apply($db) : null;
        $duplicates = $report['duplicates'] ?? $this->rule->duplicates($db);

        foreach ($duplicates as $group) {
            $this->output->writeln(sprintf('Empresa %d, código %s:', $group['company_id'], $group['code']));
            foreach ($group['products'] as $product) {
                $this->output->writeln(sprintf('  #%d %s (%s)', $product['id'], $product['name'], $product['active'] ? 'ativo' : 'inativo'));
            }
        }
        $this->output->writeln(sprintf('%d código(s) duplicado(s).', count($duplicates)));
        if ($report !== null) {
            foreach ($report['warnings'] as $warning) {
                $this->output->writeln('<comment>' . $warning . '</comment>');
            }
            $this->output->writeln($report['locked'] ? 'Índice único ativo.' : 'Índice único NÃO criado: ainda há duplicados.');
        }

        return Command::SUCCESS;
    }
}
