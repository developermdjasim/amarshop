<?php
/**
 * Admin history API for staff and products.
 * GET parameters: type=staff|product and id=<positive integer>.
 */
require_once __DIR__ . '/../auth/config.php';
require_admin();
header('Content-Type: application/json; charset=utf-8');

$type = is_string($_GET['type'] ?? null) ? trim($_GET['type']) : '';
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

// Product history is available only to CEO and MD.
if ($type === 'product' && !admin_can_manage_role_permissions((string)($_SESSION['user_role'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['error' => 'You do not have permission to view product history.']);
    exit;
}

if (!$id || $id <= 0 || !in_array($type, ['staff', 'product'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request.']);
    exit;
}

function resolve_admin_name(PDO $pdo, ?int $user_id): string
{
    if (!$user_id) {
        return '—';
    }

    static $cache = [];
    if (!array_key_exists($user_id, $cache)) {
        $stmt = $pdo->prepare('SELECT customar_name FROM admin_users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $cache[$user_id] = $row ? (string)$row['customar_name'] : 'User #' . $user_id;
    }
    return $cache[$user_id];
}

$rows = [];

if ($type === 'staff') {
    $stmt = $pdo->prepare('SELECT id, customar_name, email, phone, role, verify_status, created_at FROM admin_users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $staff = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$staff) {
        http_response_code(404);
        echo json_encode(['error' => 'Staff not found.']);
        exit;
    }

    $rows[] = [
        'time' => $staff['created_at'],
        'action' => 'Account Created',
        'detail' => 'Role: ' . $staff['role'],
        'by' => '—',
        'icon' => 'person-plus',
        'color' => 'success',
    ];

    try {
        $stmt = $pdo->prepare('SELECT name, product_code, created_at FROM products WHERE created_by = :id ORDER BY created_at DESC LIMIT 20');
        $stmt->execute([':id' => $id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
            $rows[] = [
                'time' => $product['created_at'],
                'action' => 'Product Added',
                'detail' => htmlspecialchars($product['name'] . ' [' . $product['product_code'] . ']', ENT_QUOTES, 'UTF-8'),
                'by' => resolve_admin_name($pdo, $id),
                'icon' => 'box-seam',
                'color' => 'primary',
            ];
        }

        $stmt = $pdo->prepare('SELECT name, product_code, updated_at FROM products WHERE updated_by = :id AND updated_at IS NOT NULL ORDER BY updated_at DESC LIMIT 20');
        $stmt->execute([':id' => $id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
            $rows[] = [
                'time' => $product['updated_at'],
                'action' => 'Product Updated',
                'detail' => htmlspecialchars($product['name'] . ' [' . $product['product_code'] . ']', ENT_QUOTES, 'UTF-8'),
                'by' => resolve_admin_name($pdo, $id),
                'icon' => 'pencil-square',
                'color' => 'warning',
            ];
        }

        $stmt = $pdo->prepare('SELECT name, product_code, deleted_at, delete_reason FROM products WHERE deleted_by = :id AND deleted_at IS NOT NULL ORDER BY deleted_at DESC LIMIT 20');
        $stmt->execute([':id' => $id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
            $detail = $product['name'] . ' [' . $product['product_code'] . ']';
            if (!empty($product['delete_reason'])) {
                $detail .= ' — ' . $product['delete_reason'];
            }
            $rows[] = [
                'time' => $product['deleted_at'],
                'action' => 'Product Deleted',
                'detail' => htmlspecialchars($detail, ENT_QUOTES, 'UTF-8'),
                'by' => resolve_admin_name($pdo, $id),
                'icon' => 'trash',
                'color' => 'danger',
            ];
        }
    } catch (PDOException $e) {
        // Optional audit columns may not exist on older database installations.
    }

    try {
        $stmt = $pdo->prepare('SELECT id, created_at FROM purchases WHERE created_by = :id ORDER BY created_at DESC LIMIT 10');
        $stmt->execute([':id' => $id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $purchase) {
            $rows[] = [
                'time' => $purchase['created_at'],
                'action' => 'Purchase Created',
                'detail' => 'Purchase #' . $purchase['id'],
                'by' => resolve_admin_name($pdo, $id),
                'icon' => 'bag-check',
                'color' => 'info',
            ];
        }
    } catch (PDOException $e) {
        // Purchases may not have creator tracking on older installations.
    }

    usort($rows, static fn(array $a, array $b): int => strcmp((string)($b['time'] ?? ''), (string)($a['time'] ?? '')));
    echo json_encode([
        'name' => htmlspecialchars((string)$staff['customar_name'], ENT_QUOTES, 'UTF-8'),
        'role' => htmlspecialchars((string)$staff['role'], ENT_QUOTES, 'UTF-8'),
        'email' => htmlspecialchars((string)$staff['email'], ENT_QUOTES, 'UTF-8'),
        'rows' => $rows,
    ]);
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
$stmt->execute([':id' => $id]);
$product = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$product) {
    http_response_code(404);
    echo json_encode(['error' => 'Product not found.']);
    exit;
}

if (!empty($product['created_at'])) {
    $rows[] = [
        'time' => $product['created_at'],
        'action' => 'Product Created',
        'detail' => 'Added to system',
        'by' => resolve_admin_name($pdo, !empty($product['created_by']) ? (int)$product['created_by'] : null),
        'icon' => 'plus-circle',
        'color' => 'success',
    ];
}
if (!empty($product['updated_at']) && $product['updated_at'] !== $product['created_at']) {
    $rows[] = [
        'time' => $product['updated_at'],
        'action' => 'Product Updated',
        'detail' => 'Product details were edited',
        'by' => resolve_admin_name($pdo, !empty($product['updated_by']) ? (int)$product['updated_by'] : null),
        'icon' => 'pencil-square',
        'color' => 'warning',
    ];
}
if (!empty($product['deleted_at'])) {
    $reason = !empty($product['delete_reason']) ? (string)$product['delete_reason'] : 'No reason provided';
    $rows[] = [
        'time' => $product['deleted_at'],
        'action' => 'Product Deleted',
        'detail' => 'Reason: ' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8'),
        'by' => resolve_admin_name($pdo, !empty($product['deleted_by']) ? (int)$product['deleted_by'] : null),
        'icon' => 'trash',
        'color' => 'danger',
    ];
}

try {
    $stmt = $pdo->prepare('SELECT pi.quantity, pi.purchase_price, p.created_at, p.created_by FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id WHERE pi.product_id = :id ORDER BY p.created_at DESC LIMIT 20');
    $stmt->execute([':id' => $id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $purchase) {
        $rows[] = [
            'time' => $purchase['created_at'],
            'action' => 'Stock Purchased',
            'detail' => 'Qty: ' . $purchase['quantity'] . ' @ ৳' . number_format((float)$purchase['purchase_price'], 0),
            'by' => resolve_admin_name($pdo, !empty($purchase['created_by']) ? (int)$purchase['created_by'] : null),
            'icon' => 'bag-check',
            'color' => 'info',
        ];
    }
} catch (PDOException $e) {
    // Purchase history is optional on installations without purchase tracking.
}

usort($rows, static fn(array $a, array $b): int => strcmp((string)($b['time'] ?? ''), (string)($a['time'] ?? '')));
echo json_encode([
    'name' => htmlspecialchars((string)$product['name'], ENT_QUOTES, 'UTF-8'),
    'code' => htmlspecialchars((string)$product['product_code'], ENT_QUOTES, 'UTF-8'),
    'rows' => $rows,
]);
