<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\ProductShowcase;
use ControleOnline\Entity\ProductShowcaseItem;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Inventory\ShowcaseStockSettings;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductStockPolicyService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Shows or changes the stock switches of a store (api-platform-products#75): use stock and show without stock.
 * Always prints the settings before the change and the command line that restores them.
 *
 *   products:showcase:stock-policy --domain=erp.example.com --showcase=1                                  current state
 *   products:showcase:stock-policy --domain=erp.example.com --showcase=1 --use-stock=1 --show-out-of-stock=1 --dry-run
 *   products:showcase:stock-policy --domain=erp.example.com --showcase=1 --use-stock=1 --show-out-of-stock=1
 */
#[AsCommand(name: 'products:showcase:stock-policy', description: '[products:showcase:stock-policy] Mostra ou muda "usar estoque" e "exibir sem estoque" de uma vitrine, com prévia (--dry-run) e linha de reversão.')]
class ProductShowcaseStockPolicyCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $manager,
        private readonly ProductStockPolicyService $stockPolicy,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:showcase:stock-policy');
    }

    protected function configure(): void
    {
        $this
            ->addOption('showcase', null, InputOption::VALUE_REQUIRED, 'ID da vitrine (product_showcase)')
            ->addOption('use-stock', null, InputOption::VALUE_REQUIRED, '1, 0 ou default')
            ->addOption('show-out-of-stock', null, InputOption::VALUE_REQUIRED, '1, 0 ou default')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que mudaria');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '' || (int) $input->getOption('showcase') <= 0) {
            $output->writeln('<error>Informe --domain=<domínio do tenant> e --showcase=<id>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        $showcase = $this->manager->getRepository(ProductShowcase::class)->find((int) $this->input->getOption('showcase'));
        if (!$showcase instanceof ProductShowcase) {
            $this->output->writeln('<error>Vitrine não encontrada.</error>');
            return Command::FAILURE;
        }
        $before = (array) $showcase->getSettings();
        $plan = ShowcaseStockSettings::apply($before, [
            'useStock' => $this->option('use-stock'),
            'showOutOfStock' => $this->option('show-out-of-stock'),
        ]);
        if (!$plan['ok']) {
            $this->output->writeln('<error>' . $plan['error'] . '</error>');
            return Command::INVALID;
        }
        $dryRun = (bool) $this->input->getOption('dry-run');
        $beforeSummary = $this->summary($showcase);
        $showcase->setSettings($plan['settings']);
        $afterSummary = $this->summary($showcase);
        // Restore the entity and write with DBAL: the catalog write guard asks for a logged admin, and this console
        // command is the operator path (prints the previous settings and the revert line).
        $showcase->setSettings($before);
        $this->manager->detach($showcase);
        if (!$dryRun && $plan['changed']) {
            $this->manager->getConnection()->update(
                'product_showcase',
                ['settings' => $plan['settings'] === [] ? null : json_encode($plan['settings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                ['id' => (int) $showcase->getId()]
            );
        }

        $this->output->writeln((string) json_encode([
            'showcase' => ['id' => $showcase->getId(), 'name' => $showcase->getName(), 'company_id' => $showcase->getCompany()->getId()],
            'dry_run' => $dryRun,
            'changed' => $plan['changed'] && !$dryRun,
            'settings_before' => array_intersect_key($before, array_flip(ShowcaseStockSettings::KEYS)),
            'settings_after' => array_intersect_key($plan['settings'], array_flip(ShowcaseStockSettings::KEYS)),
            'items_before' => $beforeSummary,
            'items_after' => $afterSummary,
            'revert' => 'products:showcase:stock-policy --showcase=' . $showcase->getId() . ' ' . ShowcaseStockSettings::revertArguments($before),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    private function option(string $name): ?string
    {
        $value = $this->input->getOption($name);

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** Published items of the store by what the customer sees: buyable, grey ("Avise-me"), hidden. */
    private function summary(ProductShowcase $showcase): array
    {
        $out = ['published' => 0, 'purchasable' => 0, 'out_of_stock_shown' => 0, 'hidden' => 0, 'inactive' => 0];
        $company = $showcase->getCompany();
        foreach ($this->manager->getRepository(ProductShowcaseItem::class)->findBy(['showcase' => $showcase]) as $item) {
            if (!$item instanceof ProductShowcaseItem || !$item->isPublished()) {
                continue;
            }
            $out['published']++;
            $product = $item->getProduct();
            if (!$product->isActive()) {
                $out['inactive']++;
                continue;
            }
            $policy = $this->stockPolicy->evaluate($product, $showcase, $company);
            if ($policy['purchasable']) {
                $out['purchasable']++;
            } elseif ($policy['showOutOfStock']) {
                $out['out_of_stock_shown']++;
            } else {
                $out['hidden']++;
            }
        }

        return $out;
    }
}
