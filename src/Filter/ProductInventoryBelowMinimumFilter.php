<?php

namespace ControleOnline\Filter;

use ApiPlatform\Doctrine\Orm\Filter\AbstractFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;

/**
 * ?belowMinimum=1 on product_inventories: rows with a minimum set (> 0) whose available stock is at or
 * below it. Compares two columns, which the stock filters of API Platform cannot do (api-platform-products#90,
 * Balances screen of ui-products#76). Falsy or missing values leave the query untouched.
 */
final class ProductInventoryBelowMinimumFilter extends AbstractFilter
{
    public const PROPERTY = 'belowMinimum';

    protected function filterProperty(
        string $property,
        mixed $value,
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        if ($property !== self::PROPERTY || !self::isEnabled($value)) {
            return;
        }

        $rootAlias = $queryBuilder->getRootAliases()[0];
        $queryBuilder
            ->andWhere(sprintf('%s.minimum > 0', $rootAlias))
            ->andWhere(sprintf('%s.available <= %s.minimum', $rootAlias, $rootAlias));
    }

    public static function isEnabled(mixed $value): bool
    {
        if (is_array($value)) {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    public function getDescription(string $resourceClass): array
    {
        return [
            self::PROPERTY => [
                'property' => self::PROPERTY,
                'type' => 'bool',
                'required' => false,
                'openapi' => [
                    'description' => 'Only balances with minimum > 0 and available <= minimum.',
                ],
            ],
        ];
    }
}
