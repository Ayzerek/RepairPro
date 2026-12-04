<?php
declare(strict_types=1);

require_once __DIR__.'/repair_service.php';
require_once __DIR__.'/inventory_service.php';
require_once __DIR__.'/desktop_assets/payment_view.php';

function rpReportMoney(?string $decimal): string
{
    return $decimal === null ? '—' : rpInventoryMoney($decimal);
}

function rpReportDate(?string $date, bool $withTime = false): string
{
    if (!$date || str_starts_with($date, '0000-00-00')) return '—';
    $day = substr($date, 0, 10);
    $display = implode('.', array_reverse(explode('-', $day)));
    return $withTime ? $display.' '.substr($date, 11, 5) : $display;
}

function rpReportOrderNumber(int $id): string
{
    return 'RP-'.str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

function rpReportStatus(?string $raw): string
{
    return repairCanonicalStatus(trim($raw ?? '')) ?: 'Көрсетілмеген';
}

function rpReportStatusGroups(PDO $pdo): array
{
    $groups = [];
    $query = $pdo->query('SELECT status, COUNT(*) AS total, COUNT(master_id) AS assigned
        FROM requests GROUP BY status ORDER BY status');
    foreach ($query as $record) {
        $label = rpReportStatus($record['status']);
        $groups[$label] ??= ['count' => 0, 'assigned' => 0, 'raw' => []];
        $groups[$label]['count'] += (int)$record['total'];
        $groups[$label]['assigned'] += (int)$record['assigned'];
        $groups[$label]['raw'][] = $record['status'];
    }
    $order = array_flip(['Жаңа','Алып келуді күтуде','Қабылданды','Диагностика','Диагностика жасалды',
        'Жөнделуде','Орындалуда','Тексерілуде','Дайын','Клиентке берілді']);
    uksort($groups, static fn($a, $b) => (($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX)) ?: strcmp($a, $b));
    return $groups;
}

/** Text values only. The owner-only caller escapes each value for its output format. */
function rpDepartmentReport(PDO $pdo, string $section): array
{
    $rows = [];
    $metrics = [];
    switch ($section) {
        case 'dashboard':
        case 'stages':
            $stages = $section === 'stages';
            $title = $stages ? 'Жөндеу кезеңдері бойынша есеп' : 'Сервис орталығының жиынтық есебі';
            $columns = $stages ? ['Жөндеу кезеңі','Барлығы','Шебер бекітілген','Шебер бекітілмеген']
                : ['Тапсырыс күйі','Тапсырыс саны','Барлық тапсырыстағы үлесі'];
            $groups = rpReportStatusGroups($pdo);
            $total = array_sum(array_column($groups, 'count'));
            $assigned = array_sum(array_column($groups, 'assigned'));
            foreach ($groups as $status => $group) {
                $count = $group['count'];
                $rows[] = $stages
                    ? [$status,(string)$count,(string)$group['assigned'],(string)($count - $group['assigned'])]
                    : [$status,(string)$count,number_format(100 * $count / $total, 1, ',', ' ').' %'];
            }
            $metrics = ['Барлық тапсырыс' => (string)$total];
            if ($stages) {
                $metrics['Шебер бекітілген'] = (string)$assigned;
                $metrics['Шебер бекітілмеген'] = (string)($total - $assigned);
            } else {
                $metrics['Жаңа тапсырыс'] = (string)($groups['Жаңа']['count'] ?? 0);
                $metrics['Аяқталған тапсырыс'] = (string)(($groups['Дайын']['count'] ?? 0) + ($groups['Клиентке берілді']['count'] ?? 0));
            }
            $empty = 'Әзірге тапсырыс тіркелмеген.';
            break;

        case 'orders':
        case 'finance':
            $finance = $section === 'finance';
            $title = $finance ? 'Аяқталған тапсырыстардың қаржылық есебі' : 'Тапсырыстар тізілімі';
            $columns = $finance ? ['Тапсырыс','Тіркелген күні','Клиент','Құрылғы','Күйі','Келісілген сома']
                : ['Тапсырыс','Тіркелген күні','Клиент','Құрылғы және ақау','Шебер','Күйі','Келісілген сома'];
            [$pairs] = repairColumns($pdo);
            $device = repairDeviceSelect($pairs, 0);
            $problem = repairDeviceSelect($pairs, 1);
            $filter = '';
            $values = [];
            $amountSelect = '';
            $amount = '0.00';
            if ($finance) {
                $groups = rpReportStatusGroups($pdo);
                $values = array_merge($groups['Дайын']['raw'] ?? [], $groups['Клиентке берілді']['raw'] ?? []);
                $filter = $values ? ' WHERE r.status IN ('.implode(',', array_fill(0, count($values), '?')).')' : ' WHERE 1=0';
                $amountSelect = ',COALESCE(SUM(r.agreed_price) OVER (),0) AS report_amount';
            }
            $query = repairStatement($pdo, "SELECT r.id,r.created_at,r.client_id,r.master_id,r.agreed_price,r.status,
                r.payment_required,p.price_set_at,p.owner_price,
                $device AS device,$problem AS problem,c.full_name AS client,m.full_name AS master$amountSelect
                FROM requests r LEFT JOIN users c ON c.id=r.client_id LEFT JOIN users m ON m.id=r.master_id
                LEFT JOIN repair_payments p ON p.request_id=r.id
                $filter ORDER BY r.id DESC", $values);
            foreach ($query as $r) {
                $row = [rpReportOrderNumber((int)$r['id']),rpReportDate($r['created_at']),$r['client'] ?: '#'.$r['client_id']];
                if ($finance) {
                    $row[] = $r['device'] ?: '—';
                    $amount = (string)$r['report_amount'];
                } else {
                    $row[] = implode("\n", array_filter([$r['device'],$r['problem']], static fn($v) => $v !== '' && $v !== null)) ?: '—';
                    $row[] = $r['master'] ?: ($r['master_id'] ? '#'.$r['master_id'] : 'Бекітілмеген');
                }
                $row[] = rpReportStatus($r['status']);
                $row[] = rpPayOrderPrice($r);
                $rows[] = $row;
            }
            $metrics[$finance ? 'Аяқталған тапсырыс' : 'Барлық тапсырыс'] = (string)count($rows);
            if ($finance) {
                $metrics['Келісілген сома'] = rpReportMoney($amount);
            }
            $empty = $finance ? 'Әзірге аяқталған тапсырыс жоқ.' : 'Әзірге тапсырыс тіркелмеген.';
            break;

        case 'masters':
        case 'clients':
            $masters = $section === 'masters';
            $title = $masters ? 'Шеберлердің жұмыс жүктемесі' : 'Клиенттер мен тапсырыстар есебі';
            $columns = ['ID','Аты-жөні','Электрондық пошта','Телефон','Тапсырыс саны'];
            $assigned = $masters ? 'master_id' : 'client_id';
            $scope = $masters ? "u.role='master' AND EXISTS (SELECT 1 FROM repair_staff_access a WHERE a.user_id=u.id AND a.role='master')"
                : "(u.role IN ('user','client') OR n.total IS NOT NULL)";
            $query = $pdo->query("SELECT u.id,u.full_name,u.email,u.phone,COALESCE(n.total,0) AS total
                FROM users u LEFT JOIN (SELECT $assigned AS account,COUNT(*) AS total FROM requests GROUP BY $assigned) n
                ON u.id=n.account WHERE $scope ORDER BY u.full_name,u.id");
            foreach ($query as $r) {
                $rows[] = ['#'.$r['id'],(string)$r['full_name'],$r['email'] ?: '—',$r['phone'] ?: '—',(string)$r['total']];
            }
            $metrics[$masters ? 'Бекітілген шебер' : 'Клиент саны'] = (string)count($rows);
            $empty = $masters ? 'Бекітілген шебер жоқ.' : 'Клиент тіркелмеген.';
            break;

        case 'notifications':
            $title = 'Хабарландырулар есебі';
            $columns = ['Санат','Нысан','Мәлімет'];
            $groups = rpReportStatusGroups($pdo);
            $new = $groups['Жаңа']['count'] ?? 0;
            $stock = rpInventoryOverview($pdo);
            if ($new > 0) $rows[] = ['Тапсырыстар','Жаңа тапсырыстар',$new.' тапсырыс'];
            foreach ($stock['items'] as $item) {
                if ($item['shortage'] === null || $item['shortage'] <= 0) continue;
                $rows[] = ['Қойма',$item['name'],'Қажет — '.$item['target_quantity'].' дана, бар — '.$item['quantity'].' дана, жетіспейді — '.$item['shortage'].' дана'];
            }
            $metrics = ['Жаңа тапсырыс' => (string)$new,
                'Жеткіліксіз бөлшек атауы' => (string)$stock['totals']['shortage_items'],
                'Қажетті саны белгіленбеген атау' => (string)$stock['totals']['unknown_targets']];
            $empty = 'Қазір жаңа тапсырыс немесе белгілі тапшылық жоқ.';
            break;

        case 'logs':
            $title = 'Әкімшілік әрекеттер журналы';
            $columns = ['Уақыты','Әкімші','Әрекет'];
            $actions = ['status'=>'Тапсырыстың күйін өзгерту','assign'=>'Шебер тағайындау',
                'add_item'=>'Қоймаға бөлшек қосу','delete_item'=>'Қоймадан бөлшек өшіру','update_item'=>'Қоймадағы бөлшекті жаңарту'];
            $query = $pdo->query('SELECT l.created_at,l.admin_id,l.action_text,u.full_name FROM admin_logs l
                LEFT JOIN users u ON u.id=l.admin_id ORDER BY l.created_at DESC,l.id DESC');
            foreach ($query as $r) {
                $rows[] = [rpReportDate($r['created_at'], true),$r['full_name'] ?: '#'.$r['admin_id'],$actions[$r['action_text']] ?? $r['action_text']];
            }
            $metrics['Тіркелген әрекет'] = (string)count($rows);
            $empty = 'Әзірге әрекет тіркелмеген.';
            break;

        default:
            throw new InvalidArgumentException('Есеп бөлімі табылмады.');
    }
    return compact('title','columns','rows','metrics','empty');
}
