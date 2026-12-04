<?php
// =====================================================
// TPA IMS — Shared DataTables server-side processing helper
// =====================================================
// Handles the jQuery DataTables "serverSide:true" request/response
// contract (draw/start/length/order -> {draw,recordsTotal,recordsFiltered,data})
// so each AJAX-ified listing page only has to supply its own filtered
// base query + a row renderer, instead of re-implementing paging/sorting.
//
// $baseSql    - "SELECT ... FROM ... WHERE ..." with NO LIMIT/ORDER BY.
//               Must be a single SELECT (no trailing semicolon) so it can be
//               wrapped in "SELECT COUNT(*) FROM (...) t" for the total count.
// $params     - bound params (named or positional) for $baseSql's WHERE clause.
// $columns    - ordered list of real SQL column/expression names, matching the
//               <th> order of the table, used to translate DataTables' numeric
//               order[0][column] into an ORDER BY clause.
// $rowRenderer- callable(array $row): array<string> — HTML for each <td>, in
//               the same column order as $columns.

function handleDataTableRequest(PDO $db, string $baseSql, array $params, array $columns, callable $rowRenderer, string $defaultOrderBy = ''): void {
    $draw   = (int) ($_REQUEST['draw'] ?? 1);
    $start  = max(0, (int) ($_REQUEST['start'] ?? 0));
    $length = (int) ($_REQUEST['length'] ?? 25);
    if ($length <= 0 || $length > 200) $length = 25;

    $orderCol = $_REQUEST['order'][0]['column'] ?? null;
    $orderDir = strtolower($_REQUEST['order'][0]['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

    $countStmt = $db->prepare("SELECT COUNT(*) FROM ($baseSql) t");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $orderBy = $defaultOrderBy !== '' ? "ORDER BY $defaultOrderBy" : '';
    if ($orderCol !== null && isset($columns[(int) $orderCol])) {
        $orderBy = 'ORDER BY ' . $columns[(int) $orderCol] . ' ' . $orderDir;
    }

    // LIMIT values are cast to int above (not placeholders) because PDO cannot
    // mix named and positional placeholders, and callers may use either style
    // for $baseSql's own WHERE clause.
    $sql  = "$baseSql $orderBy LIMIT $start, $length";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $rows = array_map($rowRenderer, $stmt->fetchAll(PDO::FETCH_ASSOC));

    header('Content-Type: application/json');
    echo json_encode([
        'draw'            => $draw,
        'recordsTotal'    => $total,
        'recordsFiltered' => $total,
        'data'            => $rows,
    ]);
    exit;
}
