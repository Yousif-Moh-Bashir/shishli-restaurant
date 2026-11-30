<?php

namespace App\Services\Finance;

final class ItemProfitTotals
{
    public static function line(string $quantity, string $price, string $cost): array
    {
        $sales = bcmul($quantity, $price, 6);
        $production = bcmul($quantity, $cost, 6);

        return ['sales' => $sales, 'cost' => $production, 'profit' => bcsub($sales, $production, 6)];
    }

    public static function summarize(array $lines): array
    {
        $totals = ['quantity' => '0.0000', 'sales' => '0.000000', 'cost' => '0.000000', 'profit' => '0.000000'];
        $items = [];
        $complete = false;
        $unpriced = false;
        foreach ($lines as $line) {
            if ($line['excluded']) {
                continue;
            }
            $complete = true;
            if ($line['item_uuid']) {
                $items[$line['item_uuid']] = true;
            }
            $totals['quantity'] = bcadd($totals['quantity'], $line['quantity'] ?? '0', 4);
            if ($line['sales'] === null) {
                $unpriced = true;

                continue;
            }
            foreach (['sales', 'cost', 'profit'] as $field) {
                $totals[$field] = bcadd($totals[$field], $line[$field], 6);
            }
        }
        $totals['items'] = count($items);
        $totals['complete'] = $complete && ! $unpriced;
        $totals['margin'] = bccomp($totals['sales'], '0', 6) === 0
            ? null : bcdiv(bcmul($totals['profit'], '100', 6), $totals['sales'], 4);

        return $totals;
    }
}
