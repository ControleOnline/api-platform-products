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
 * Price floor from the real cost and the configured components (api-platform-products#26).
 *
 *   products:price:floor --domain=<t> --company=1 --preview [--product=10,11]      read only: cost, fees, components, floor
 *   products:price:floor --domain=<t> --company=1 --recalculate --product=10 [--no-price-push]  recalculate only these products
 *   products:price:floor --domain=<t> --company=1 --enable [--dry-run]  price automation on
 *   products:price:floor --domain=<t> --company=1 --disable             price automation off (floors kept)
 *   products:price:floor --domain=<t> --company=1 --clear               remove the floors (backup first)
 *   products:price:floor --domain=<t> --restore=var/backups/products-price-floor-....json
 */
#[AsCommand(name: 'products:price:floor', description: 'Piso de preço pelo custo real + frete + tarifa do canal + imposto + margem configurados: prévia, recálculo por produto, ligar/desligar e restaurar.')]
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
            ->addOption('preview', null, InputOption::VALUE_NONE, 'Só leitura: preço atual, custo real, componentes, status e o piso')
            ->addOption('recalculate', null, InputOption::VALUE_NONE, 'Recalcula e grava o piso só dos produtos de --product (e envia aos canais)')
            ->addOption('product', null, InputOption::VALUE_REQUIRED, 'IDs dos produtos separados por vírgula')
            ->addOption('no-price-push', null, InputOption::VALUE_NONE, 'Com --recalculate: grava sem enviar aos canais')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Liga o preço automático (auto-manage-price-enabled=1)')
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

        $productIds = array_values(array_filter(array_map('intval', explode(',', (string) $input->getOption('product')))));
        if ($input->getOption('recalculate')) {
            if ($productIds === []) {
                $output->writeln('<error>--recalculate exige --product=<ids>.</error>');
                return Command::INVALID;
            }
            if ($dryRun) {
                return $this->write($output, $this->autoManageService->pricePreview($company, $productIds));
            }
            return $this->write($output, $this->autoManageService->recalculate($company, !$input->getOption('no-price-push'), $productIds));
        }
        if ($input->getOption('clear')) {
            return $this->write($output, $this->floorService->clear($companyId, $dryRun, $backupDir));
        }
        if ($input->getOption('enable') || $input->getOption('disable')) {
            return $this->write($output, $this->floorService->setPriceAutomation($companyId, (bool) $input->getOption('enable'), $dryRun));
        }
        if ($input->getOption('preview')) {
            $preview = $this->autoManageService->pricePreview($company, $productIds !== [] ? $productIds : null);
            if ($input->getOption('json')) {
                return $this->write($output, $preview);
            }
            $items = array_values(array_filter($preview['items'], static fn(array $r): bool => $r['marketplace_stock']));
            $rises = array_values(array_filter($items, static fn(array $r): bool => $r['minimum'] !== null && $r['minimum'] > $r['price'] + 0.004));
            $loss = array_values(array_filter($items, static fn(array $r): bool => $r['net_margin_pct_at_price'] !== null && $r['net_margin_pct_at_price'] < 0));
            $below = array_values(array_filter($items, static fn(array $r): bool => $r['minimum'] !== null && $r['price'] < $r['minimum'] - 0.004));
            $missing = [];
            foreach ($items as $r) {
                foreach ($r['missing_config'] as $key) {
                    $missing[$key] = ($missing[$key] ?? 0) + 1;
                }
            }
            $increases = array_map(static fn(array $r): float => ($r['minimum'] - $r['price']) / $r['price'] * 100, array_filter($rises, static fn(array $r): bool => $r['price'] > 0));
            $output->writeln(json_encode([
                'products_marketplace' => count($items),
                'with_range' => count(array_filter($items, static fn(array $r): bool => $r['minimum'] !== null)),
                'loss_at_current_price' => count($loss),
                'minimum_above_current' => count($rises),
                'avg_increase_pct' => $increases === [] ? 0 : round(array_sum($increases) / count($increases), 1),
                'max_increase_pct' => $increases === [] ? 0 : round(max($increases), 1),
                'price_below_floor' => count($below),
                'status' => array_count_values(array_map(static fn(array $r): string => (string) $r['pricing_status'], $items)),
                'missing_config' => $missing,
                'fee_sources' => array_count_values(array_column($items, 'fee_source')),
                'flex_cost_configured' => (bool) ($items[0]['flex_cost_configured'] ?? false),
                'packaging_note' => 'embalagem e frete Flex próprio vazios contam como 0',
                'formula' => \ControleOnline\Service\AutoManage\PriceFloorComponents::FORMULA,
                'settings' => array_intersect_key($preview['settings'], array_flip(['minMarkupPct', 'targetMarkupPct', 'mercadoLivreFeePct', 'taxPct', 'priceEnabled', 'feeHistoryDays'])),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $output->writeln('id;sku;preco_atual;piso_gravado;status;faltando;custo_real;origem_custo;embalagem;fixo_e_frete_un;comissao_pct;origem_taxa;imposto_pct;margem_min_pct;margem_liq_no_preco_atual;piso;max');
            foreach ($items as $r) {
                $c = $r['price_components'] ?? [];
                $output->writeln(implode(';', [
                    $r['product_id'], $r['sku'], self::n($r['price']), self::n($r['price_floor']), (string) $r['pricing_status'], implode(',', $r['missing_config']),
                    self::n($r['unit_cost']), (string) $r['cost_source'], self::n($r['packaging_cost']), self::n($r['fixed_fee']), self::n($r['fee_pct']), (string) $r['fee_source'],
                    self::n($r['tax_pct'] !== null ? $r['tax_pct'] + $r['extra_tax_pct'] : null), self::n($c['min_margin_pct'] ?? null), self::n($r['net_margin_pct_at_price'], 1),
                    self::n($r['minimum']), self::n($r['maximum']),
                ]));
            }
            return Command::SUCCESS;
        }

        $output->writeln('<error>Use --preview, --recalculate, --enable, --disable, --clear ou --restore.</error>');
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
