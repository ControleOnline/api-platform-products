<?php

namespace ControleOnline\Service\AutoManage;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Units sold per product and per stock they left (order_product.out_inventory_id), for the Full minimum/maximum
 * (api-platform-products#84). Same sale filter as the auto management: real status open/closed, root items only.
 */
class SalesByStockReader
{
    public const SALE_REAL_STATUSES = ['open', 'closed'];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    /** @return array<int, array<int, float>> product id => stock (out_inventory) id => units sold */
    public function read(int $companyId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $sales = [];
        foreach ($this->manager->getConnection()->fetchAllAssociative(
            'SELECT op.product_id, op.out_inventory_id, SUM(op.quantity) AS qty
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             WHERE o.provider_id = :company AND o.order_type = :type AND s.real_status IN (:statuses)
               AND op.order_product_id IS NULL AND op.out_inventory_id IS NOT NULL AND o.order_date BETWEEN :start AND :end
             GROUP BY op.product_id, op.out_inventory_id',
            [
                'company' => $companyId,
                'type' => 'sale',
                'statuses' => self::SALE_REAL_STATUSES,
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $end->format('Y-m-d H:i:s'),
            ],
            ['statuses' => ArrayParameterType::STRING]
        ) as $row) {
            $sales[(int) $row['product_id']][(int) $row['out_inventory_id']] = (float) $row['qty'];
        }

        return $sales;
    }
}
