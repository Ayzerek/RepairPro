<?php
declare(strict_types=1);

function rpPayHasPrice($value): bool
{
    return is_scalar($value) && preg_match('/\A\d+(?:\.\d{1,2})?\z/D', (string)$value)
        && preg_match('/[1-9]/', (string)$value);
}

function rpPayPriceText($value): string
{
    if (!rpPayHasPrice($value)) return 'Баға есептелуде';
    [$whole, $fraction] = array_pad(explode('.', (string)$value, 2), 2, '');
    $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', $whole);
    return $whole . (trim($fraction, '0') !== '' ? ',' . str_pad($fraction, 2, '0') : '') . ' ₸';
}

function rpPayOrderLabel(array $row): string
{
    if (!empty($row['accepted_at'])) return 'Тапсырыс қабылданды';
    if (rpPayNeedsPrice($row)) return 'Баға есептелуде';
    return match ($row['payment_stage'] ?? $row['state'] ?? 'unselected') {
        'submitted' => 'Төлем тексерілуде',
        'confirmed' => 'Төлем расталды',
        'rejected' => 'Төлем расталмады',
        default => 'Төлем күтілуде',
    };
}

function rpPayNeedsPrice(array $row): bool
{
    if (isset($row['needs_price'])) return (bool)$row['needs_price'];
    $amount = $row['agreed_price'] ?? $row['amount'] ?? null;
    return !rpPayHasPrice($amount) || (!empty($row['payment_required'])
        && (empty($row['price_set_at']) || rpPayPriceText($row['owner_price'] ?? null) !== rpPayPriceText($amount)));
}

function rpPayOrderPrice(array $row): string
{
    return rpPayNeedsPrice($row) ? 'Баға есептелуде' : rpPayPriceText($row['agreed_price'] ?? $row['amount'] ?? null);
}
