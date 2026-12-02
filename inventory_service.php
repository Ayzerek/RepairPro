<?php
declare(strict_types=1);

class RepairInventoryError extends RuntimeException {}

function rpInventoryNameColumn(PDO $pdo): string
{
    $columns = $pdo->query('SHOW COLUMNS FROM inventory')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('item_name', $columns, true)) return 'item_name';
    if (in_array('name', $columns, true)) return 'name';
    throw new RuntimeException('Қоймадағы бөлшек атауының бағаны табылмады.');
}

function rpInventoryVersion(array $item): string
{
    return hash('sha256', json_encode([(int)$item['id'], (string)$item['name'], (int)$item['quantity'],
        $item['target_quantity'] === null ? null : (int)$item['target_quantity'], (string)$item['price']], JSON_THROW_ON_ERROR));
}

/** Items and totals come from the same database snapshot. Currency fields are exact decimal strings. */
function rpInventoryOverview(PDO $pdo): array
{
    $name = rpInventoryNameColumn($pdo);
    $rows = $pdo->query("SELECT measured.*,
        COUNT(*) OVER () AS total_items, SUM(quantity) OVER () AS total_quantity,
        COALESCE(SUM(target_quantity) OVER (),0) AS total_target,
        SUM(target_quantity IS NULL) OVER () AS unknown_targets,
        COALESCE(SUM(shortage>0) OVER (),0) AS shortage_items,
        COALESCE(SUM(shortage) OVER (),0) AS total_shortage,
        SUM(stock_value) OVER () AS total_value,
        COALESCE(SUM(shortage*price) OVER (),0.00) AS total_reorder,
        shortage*price AS reorder_cost
        FROM (SELECT id, $name AS name, quantity, target_quantity, price, quantity*price AS stock_value,
                     GREATEST(0,CAST(target_quantity AS SIGNED)-CAST(quantity AS SIGNED)) AS shortage FROM inventory) measured
        ORDER BY name,id")->fetchAll(PDO::FETCH_ASSOC);
    $first = $rows[0] ?? [];
    $totals = [
        'item_count'=>(int)($first['total_items']??0), 'quantity'=>(int)($first['total_quantity']??0),
        'target_quantity'=>(int)($first['total_target']??0), 'unknown_targets'=>(int)($first['unknown_targets']??0),
        'shortage_items'=>(int)($first['shortage_items']??0), 'shortage'=>(int)($first['total_shortage']??0),
        'stock_value'=>(string)($first['total_value']??'0.00'), 'reorder_cost'=>(string)($first['total_reorder']??'0.00'),
    ];
    $items = [];
    foreach ($rows as $row) {
        $items[] = ['id'=>(int)$row['id'], 'name'=>$row['name'], 'quantity'=>(int)$row['quantity'],
            'target_quantity'=>$row['target_quantity'] === null ? null : (int)$row['target_quantity'],
            'price'=>(string)$row['price'], 'shortage'=>$row['shortage'] === null ? null : (int)$row['shortage'],
            'stock_value'=>(string)$row['stock_value'], 'reorder_cost'=>$row['reorder_cost'] === null ? null : (string)$row['reorder_cost'],
            'version'=>rpInventoryVersion($row)];
    }
    return ['items'=>$items, 'totals'=>$totals];
}

function rpInventoryMoney(string $decimal): string
{
    [$whole,$fraction] = array_pad(explode('.', $decimal, 2), 2, '00');
    $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', $whole);
    return $grouped . (trim($fraction,'0') === '' ? '' : ',' . str_pad($fraction, 2, '0')) . ' ₸';
}

function rpInventoryNumber($raw, int $maximum): int
{
    $text = is_string($raw) || is_int($raw) ? trim((string)$raw) : '';
    if (!preg_match('/^\d{1,10}$/D', $text) || (int)$text > $maximum) {
        throw new RepairInventoryError('Қор санын нөл немесе оң бүтін санмен енгізіңіз.', 422);
    }
    return (int)$text;
}

function rpInventoryFields(array $input): array
{
    $name = is_string($input['item_name'] ?? null) ? trim($input['item_name']) : '';
    $price = str_replace(',', '.', is_scalar($input['price'] ?? null) ? trim((string)$input['price']) : '');
    if (!preg_match('/^.{1,150}$/usD',$name)) throw new RepairInventoryError('Бөлшек атауы 1–150 таңбадан тұруы керек.', 422);
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $price)) throw new RepairInventoryError('Бірлік бағасын тиынына дейін дәл енгізіңіз.', 422);
    $quantity = rpInventoryNumber($input['quantity'] ?? null, 2147483647);
    $target = $input['target_quantity'] ?? '';
    $target = $target === '' ? null : rpInventoryNumber($target, 4294967295);
    return [$name, $quantity, $target, $price];
}

function rpInventoryMutate(PDO $pdo, int $ownerId, string $action, array $input): void
{
    require_once __DIR__.'/auth.php';
    $nameColumn = rpInventoryNameColumn($pdo);
    $fields = $action === 'delete_item' ? [] : rpInventoryFields($input);
    $pdo->beginTransaction();
    try {
        $principal = $pdo->prepare("SELECT user_id FROM repair_staff_access WHERE user_id=? AND owner_slot=1 FOR UPDATE");
        $principal->execute([$ownerId]);
        if (!$principal->fetchColumn() || !rpStaffSessionMatches($pdo,$ownerId,'admin')) {
            throw new RepairInventoryError('Қойманы өзгертуге рұқсат жоқ.', 403);
        }
        if ($action === 'add_item') {
            $add = $pdo->prepare("INSERT INTO inventory ($nameColumn,quantity,target_quantity,price) VALUES(?,?,?,?)");
            $add->execute($fields);
        } else {
            if (!in_array($action,['update_item','delete_item'],true)) throw new RepairInventoryError('Әрекет табылмады.', 400);
            $id = rpInventoryNumber($input['id'] ?? null, 2147483647);
            $select = $pdo->prepare("SELECT id,$nameColumn AS name,quantity,target_quantity,price FROM inventory WHERE id=? FOR UPDATE");
            $select->execute([$id]);
            $current = $select->fetch(PDO::FETCH_ASSOC);
            if (!$current || !is_string($input['version'] ?? null) || !hash_equals(rpInventoryVersion($current),$input['version'])) {
                throw new RepairInventoryError('Бұл бөлшек өзгертілген немесе өшірілген. Соңғы деректерді қарап, әрекетті қайталаңыз.',409);
            }
            if ($action === 'delete_item') {
                $pdo->prepare('DELETE FROM inventory WHERE id=?')->execute([$id]);
            } else {
                $change = $pdo->prepare("UPDATE inventory SET $nameColumn=?,quantity=?,target_quantity=?,price=? WHERE id=?");
                $change->execute([...$fields, $id]);
            }
        }
        $pdo->prepare('INSERT INTO admin_logs(admin_id,action_text,created_at) VALUES(?,?,NOW())')->execute([$ownerId,$action]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
