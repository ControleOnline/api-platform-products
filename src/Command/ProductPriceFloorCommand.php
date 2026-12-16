<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductAutoManageService;
use ControleOnline\Service\ProductPriceFloorService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Price floor of the automatic price while the cost is an estimate (api-platform-products#48).
 *
 *   products:price:floor --domain=<t> --company=1 --preview            read only: price, fees, cost, margin, new range
 *   products:price:floor --domain=<t> --company=1 --snapshot [--refresh] [--dry-run]   store today's price as floor
 *   products:price:floor --domain=<t> --company=1 --from-ml-snapshot=<file> [--dry-run]  floors = listing prices of a ML snapshot
 *   products:price:floor --domain=<t> --company=1 --enable [--dry-run]  price automation on, with floor
 *   products:price:floor --domain=<t> --company=1 --disable             price automation off (floors kept)
 *   products:price:floor --domain=<t> --company=1 --clear               remove the floors (backup first)
 *   products:price:floor --domain=<t> --restore=var/backups/products-price-floor-....json
 */
#[AsCommand(name: 'products:price:floor', description: 'Piso do preço automático (preço do dia) enquanto o custo é estimado: prévia, snapshot, ligar/desligar e restaurar.')]
class ProductPriceFloorCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly ProductPriceFloorService $floorService,
        private readonly ProductAutoManageService $autoManageService,
        private readonly EntityManagerInterface $manager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:price:floor');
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
            ->addOption('preview', null, InputOption::VALUE_NONE, 'Só leitura: preço atual, taxas, custo, margem no preço atual e a nova faixa')
            ->addOption('snapshot', null, InputOption::VALUE_NONE, 'Grava o preço de hoje do anúncio ML como piso (preço do produto só sem anúncio)')
            ->addOption('from-ml-snapshot', null, InputOption::VALUE_REQUIRED, 'Grava como piso o preço de cada anúncio num snapshot do mercadolivre:pricing:sync --snapshot')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Com --snapshot: regrava também os pisos existentes')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Liga o preço automático com piso (auto-manage-price-enabled=1, auto-manage-price-floor-enabled=1)')
            ->addOption('disable', null, InputOption::VALUE_NONE, 'Desliga o preço automático (auto-manage-price-enabled=0); os pisos ficam')
            ->addOption('clear', null, InputOption::VALUE_NONE, 'Remove os pisos da empresa')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Restaura os pisos de um backup deste comando')
            ->addOption('backup-dir', null, InputOption::VALUE_REQUIRED, 'Pasta do backup JSON (padrão: var/backups)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Saída completa em JSON');
    }

    private function handle(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $backupDir = (string) ($input->getOption('backup-dir') ?: getcwd() . '/var/backups');
        if ($file = $input->getOption('restore')) {
            return $this->write($output, $this->floorService->restore((string) $file, $dryRun));
        }
        $companyId = (int) $input->getOption('company');
        $company = $companyId > 0 ? $this->manager->getRepository(People::class)->find($companyId) : null;
        if (!$company instanceof People) {
            $output->writeln('<error>Informe --company (empresa existente).</error>');
            return Command::INVALID;
        }

        if ($file = $input->getOption('from-ml-snapshot')) {
            $result = $this->floorService->fromMarketplaceSnapshot($companyId, (string) $file, $dryRun, $backupDir);
            if (!$input->getOption('json')) {
                $result['items'] = array_values(array_filter($result['items'], static fn(array $r): bool => $r['action'] !== 'keep'));
            }
            return $this->write($output, $result);
        }
        if ($input->getOption('snapshot')) {
            $result = $this->floorService->snapshot($companyId, (bool) $input->getOption('refresh'), $dryRun, $backupDir);
            if (!$input->getOption('json')) {
                $result['items'] = array_values(array_filter($result['items'], static fn(array $r): bool => $r['action'] !== 'keep'));
            }
            return $this->write($output, $result);
        }
        if ($input->getOption('clear')) {
            return $this->write($output, $this->floorService->clear($companyId, $dryRun, $backupDir));
        }
        if ($input->getOption('enable') || $input->getOption('disable')) {
            return $this->write($output, $this->floorService->setPriceAutomation($companyId, (bool) $input->getOption('enable'), $dryRun));
        }
        if ($input->getOption('preview')) {
            $preview = $this->autoManageService->pricePreview($company, true);
            if ($input->getOption('json')) {
                return $this->write($output, $preview);
            }
            $items = array_values(array_filter($preview['items'], static fn(array $r): bool => $r['marketplace_stock']));
            $rises = array_values(array_filter($items, static fn(array $r): bool => $r['minimum'] !== null && $r['minimum'] > $r['price'] + 0.004));
            $loss = array_values(array_filter($items, static fn(array $r): bool => $r['net_margin_pct_at_price'] !== null && $r['net_margin_pct_at_price'] < 0));
            $below = array_values(array_filter($items, static fn(array $r): bool => $r['minimum'] !== null && $r['price_floor'] !== null && $r['minimum'] < $r['price_floor'] - 0.004));
            $increases = array_map(static fn(array $r): float => ($r['minimum'] - $r['price']) / $r['price'] * 100, array_filter($rises, static fn(array $r): bool => $r['price'] > 0));
            $output->writeln(json_encode([
                'products_marketplace' => count($items),
                'with_range' => count(array_filter($items, static fn(array $r): bool => $r['minimum'] !== null)),
                'loss_at_current_price' => count($loss),
                'minimum_above_current' => count($rises),
                'avg_increase_pct' => $increases === [] ? 0 : round(array_sum($increases) / count($increases), 1),
                'max_increase_pct' => $increases === [] ? 0 : round(max($increases), 1),
                'minimum_below_floor' => count($below),
                'fee_sources' => array_count_values(array_column($items, 'fee_source')),
                'flex_cost_configured' => (bool) ($items[0]['flex_cost_configured'] ?? false),
                'packaging_note' => 'embalagem e frete Flex próprio vazios contam como 0',
                'settings' => array_intersect_key($preview['settings'], array_flip(['minMarkupPct', 'targetMarkupPct', 'mercadoLivreFeePct', 'taxPct', 'priceEnabled', 'priceFloorEnabled', 'feeHistoryDays'])),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $output->writeln('id;sku;preco_atual;piso;taxa_efetiva_pct;comissao_pct;fixo_e_frete_un;origem_taxa;imposto_pct;custo;embalagem;origem_custo;margem_liq_no_preco_atual;min_calculado;min;max');
            foreach ($items as $r) {
                $output->writeln(implode(';', [
                    $r['product_id'], $r['sku'], self::n($r['price']), self::n($r['price_floor']), self::n($r['effective_fee_pct']), self::n($r['fee_pct']), self::n($r['fixed_fee']), $r['fee_source'],
                    self::n($r['tax_pct'] + $r['extra_tax_pct']), self::n($r['unit_cost']), self::n($r['packaging_cost']), (string) $r['cost_source'], self::n($r['net_margin_pct_at_price'], 1),
                    self::n($r['calculated_minimum']), self::n($r['minimum']), self::n($r['maximum']),
                ]));
            }
            return Command::SUCCESS;
        }

        $output->writeln('<error>Use --preview, --snapshot, --enable, --disable, --clear ou --restore.</error>');
        return Command::INVALID;
    }

    private function write(OutputInterface $output, array $data): int
    {
        $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }

    private static function n(mixed $value, int $decimals = 2): string
    {
        return $value === null ? '' : number_format((float) $value, $decimals, ',', '');
    }
}
