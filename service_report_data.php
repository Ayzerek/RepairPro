<?php
declare(strict_types=1);
require_once __DIR__.'/inventory_service.php';
require_once __DIR__.'/repair_service.php';

function rpStockDocument(PDO $pdo, bool $purchase): array
{
    $stock = rpInventoryOverview($pdo);
    $totals = $stock['totals'];
    $rows = [];
    foreach ($stock['items'] as $item) {
        $shortage = $item['shortage'];
        if ($purchase && ($shortage === null || $shortage <= 0)) continue;
        $row = [$item['name'], (string)$item['quantity'], $item['target_quantity'] ?? 'Белгіленбеген',
            $shortage ?? '—', rpInventoryMoney($item['price'])];
        if (!$purchase) $row[] = rpInventoryMoney($item['stock_value']);
        $row[] = $item['reorder_cost'] === null ? '—' : rpInventoryMoney($item['reorder_cost']);
        $rows[] = $row;
    }
    $columns = ['Бөлшек', 'Қолда, дана', 'Мақсатты қор, дана', 'Жетіспейді, дана', 'Бірлік бағасы, ₸'];
    if (!$purchase) $columns[] = 'Қор құны, ₸';
    $columns[] = 'Сатып алу құны, ₸';
    $metrics = $purchase
        ? ['Толықтырылатын атау' => $totals['shortage_items'], 'Сатып алу қажет' => $totals['shortage'].' дана',
            'Сатып алу сомасы' => rpInventoryMoney($totals['reorder_cost'])]
        : ['Бөлшек түрлері' => $totals['item_count'], 'Қолдағы қор' => $totals['quantity'].' дана',
            'Қордың жалпы құны' => rpInventoryMoney($totals['stock_value']),
            'Сатып алу қажет' => $totals['shortage'].' дана', 'Сатып алу сомасы' => rpInventoryMoney($totals['reorder_cost'])];
    $unknown = $totals['unknown_targets'];
    $note = $unknown ? $unknown.' бөлшек түріне мақсатты қор белгіленбеген. Олар үшін сатып алу саны мен сомасы есептелмеді.' : '';
    return ['title' => $purchase ? 'Сатып алу тізімі' : 'Қойма қалдығының есебі', 'columns' => $columns,
        'metrics' => $metrics, 'rows' => $rows, 'note' => $note,
        'empty' => !$totals['item_count'] ? 'Қоймаға әлі бөлшек қосылмаған.' : 'Белгіленген қор бойынша сатып алынатын бөлшек жоқ.'];
}

function rpServiceDocumentList(PDO $pdo, int $ownerId, string $section, string $day, ?int $parent): array
{
    $definitions = [
        'schedule' => ['Қабылдау кестесі', ['Уақыт','Өтінім','Клиент','Құрылғы','Тапсыру тәсілі']],
        'courier' => ['Курьерлік жеткізу тізілімі', ['Өтінім','Клиент','Құрылғы','Алып кету мекенжайы','Жеткізу күйі']],
        'intake' => ['Қабылданған құрылғылар журналы', ['Қабылданған уақыт','Өтінім','Клиент','Құрылғы','Тапсыру тәсілі']],
        'warranty' => ['Кепілдіктер мен қайта жүгінулер', ['Өтінім','Құрылғы','Клиент','Кепілдік бойынша жазба','Кепілдік мерзімі']],
        'service_orders' => ['Сервистегі өтінімдер', ['Өтінім','Клиент','Құрылғы','Жазылған күні','Қабылданған уақыт','Күйі']],
    ];
    [$title, $columns] = $definitions[$section];
    $records = repairStaffRequests($pdo, $ownerId, 'admin', $section === 'schedule' ? $day : null);
    $courierStates = ['requested'=>'Курьер сұралды', 'assigned'=>'Курьер тағайындалды',
        'picked_up'=>'Құрылғы алынды', 'delivered'=>'Сервиске жеткізілді'];
    $formatDate = static fn($value) => $value ? (new DateTimeImmutable($value))->format(strlen((string)$value) > 10 ? 'd.m.Y H:i' : 'd.m.Y') : '—';
    $ticket = static fn($id) => sprintf('RP-%04d', $id);
    $rows = [];
    foreach ($records as $r) {
        $id = $ticket($r['id']);
        $client = $r['client_name'] ?: '—';
        $device = $r['device'] ?: '—';
        $courier = $r['delivery_method'] === 'courier';
        $method = $courier ? 'Курьер' : 'Сервиске әкелу';
        switch ($section) {
            case 'schedule':
                $rows[] = [$r['slot_time'] ?: '—', $id, $client, $device, $method];
                break;
            case 'courier':
                if ($courier) $rows[] = [$id, $client, $device, $r['courier_address'] ?: '—', $courierStates[$r['courier_status']] ?? '—'];
                break;
            case 'intake':
                if ($r['received_at']) $rows[] = [$formatDate($r['received_at']), $id, $client, $device, $method];
                break;
            case 'warranty':
                if ($parent !== null && $r['warranty_parent_id'] !== $parent) break;
                if (!$r['warranty_until'] && !$r['warranty_parent_id'] && !$r['is_finished']) break;
                $description = $r['warranty_part'] ?: 'Кепілдік рәсімделмеген';
                if ($r['warranty_parent_id']) $description = 'Қайта жүгіну · '.$ticket($r['warranty_parent_id']).($r['warranty_part'] ? ' · '.$r['warranty_part'] : '');
                $rows[] = [$id, $device, $client, $description, $formatDate($r['warranty_until'])];
                break;
            case 'service_orders':
                $rows[] = [$id, $client, $device, $formatDate($r['bring_date']), $formatDate($r['received_at']), $r['status'] ?: '—'];
                break;
        }
    }
    $metrics = ['Өтінім саны' => count($rows)];
    if ($section === 'schedule') $metrics = ['Қабылдау күні' => $formatDate($day)] + $metrics;
    if ($section === 'warranty' && $parent !== null) $metrics = ['Бастапқы өтінім' => $ticket($parent)] + $metrics;
    return ['title'=>$title, 'columns'=>$columns, 'rows'=>$rows, 'metrics'=>$metrics,
        'empty'=>$section === 'schedule' ? 'Осы күнге жазылған өтінім жоқ.' : 'Бұл бөлімде есепке кіретін жазба жоқ.'];
}
