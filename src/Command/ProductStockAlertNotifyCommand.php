<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductStockAlertService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Lock\LockFactory;

/**
 * "Avise-me quando chegar" (api-platform-products#75): answers the pending requests whose product is sellable again.
 *
 *   products:stock-alert:notify --domain=<t> [--company=1] [--dry-run]
 */
#[AsCommand(name: 'products:stock-alert:notify', description: 'Avisa os clientes que pediram "Avise-me quando chegar" quando o produto volta ao estoque.')]
class ProductStockAlertNotifyCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly ProductStockAlertService $alerts,
        private readonly EntityManagerInterface $manager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:stock-alert:notify');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people); sem ele, todas')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra quantos avisos sairiam');
    }

    protected function runCommand(): int
    {
        $companyId = (int) $this->input->getOption('company');
        $company = $companyId > 0 ? $this->manager->getRepository(People::class)->find($companyId) : null;
        if ($companyId > 0 && !$company instanceof People) {
            $this->output->writeln('<error>Empresa não encontrada.</error>');
            return Command::INVALID;
        }

        $result = $this->alerts->notifyAvailable($company, (bool) $this->input->getOption('dry-run'));
        $this->output->writeln(json_encode($result));

        return Command::SUCCESS;
    }
}
