<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/image.php';

$cart = $_SESSION['cart'] ?? [];
$total = 0;

// Helper function para sa ligtas na pag-resolve ng Google Drive image o local path
function getCartItemImageSrc($image_value) {
    $img_src = '../assets/images/no-image.png';

    if (!empty($image_value)) {
        $image_value = trim($image_value);
        $file_id = '';

        if (stripos($image_value, 'data:image/') === 0) {
            $img_src = $image_value;
        } elseif (filter_var($image_value, FILTER_VALIDATE_URL)) {
            $parsed_url = parse_url($image_value);
            $host = strtolower($parsed_url['host'] ?? '');

            if ($host === 'drive.google.com' || $host === 'docs.google.com') {
                parse_str($parsed_url['query'] ?? '', $query_params);

                if (!empty($query_params['id'])) {
                    $file_id = $query_params['id'];
                } elseif (preg_match('#/file/d/([A-Za-z0-9_-]+)#', $parsed_url['path'] ?? '', $matches)) {
                    $file_id = $matches[1];
                }

                if ($file_id !== '') {
                    $img_src = '../drive-image.php?id=' . urlencode($file_id);
                }
            } else {
                $img_src = $image_value;
            }
        } elseif (preg_match('/^[A-Za-z0-9_-]{20,}$/', $image_value) && !str_contains($image_value, '/')) {
            $img_src = '../drive-image.php?id=' . urlencode($image_value);
        } else {
            $clean_path = ltrim($image_value, '/');
            if (str_starts_with($clean_path, '../')) {
                $img_src = $clean_path;
            } else {
                $img_src = '../' . $clean_path;
            }
        }
    }
    return $img_src;
}

// Kalkulahin ang total nang ligtas
foreach ($cart as $item) {
    $price = $item['price'] ?? 0;
    $qty = $item['qty'] ?? 0;
    $total += (float)$price * (int)$qty;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Shopping Cart</title>
    <link rel="icon" type="image/jpeg" href="../assets/logo.jpg?v=20261128">
    <link rel="shortcut icon" type="image/jpeg" href="../assets/logo.jpg?v=20261128">
    <link rel="apple-touch-icon" href="../assets/logo.jpg?v=20261128">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        .cart-img { width: 50px; height: 50px; object-fit: cover; }
        @media (max-width: 576px) {
            .cart-img { width: 40px; height: 40px; }
            .table font-size-sm { font-size: 0.85rem; }
        }
    </style>
</head>
<body class="bg-light">
<div class="container py-3 py-md-5">
    <div class="card border-0 shadow-sm p-3 p-md-4">
        <h3 class="mb-4 text-dark fs-4 fs-md-3"><i class="bi bi-cart4 text-primary"></i> Shopping Cart</h3>
        
        <?php if (!empty($cart)): ?>
            <div class="table-responsive">
                <table class="table align-middle text-nowrap text-md-wrap">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th>Price</th>
                            <style>/* Adjust column widths if needed */</style>
                            <th style="min-width: 140px;">Quantity</th>
                            <th>Subtotal</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
    <?php 
    foreach ($cart as $key => $item): 
        if (!empty($item['variant_id'])) {
            $stmt = $pdo->prepare("SELECT stock FROM product_variants WHERE id = :id");
            $stmt->execute([':id' => $item['variant_id']]);
        } else {
            $stmt = $pdo->prepare("SELECT stock FROM products WHERE id = :id");
            $stmt->execute([':id' => $item['id']]);
        }
        $stock_data = $stmt->fetch(PDO::FETCH_ASSOC);
        $max_stock = $stock_data['stock'] ?? 0;

        // Resolve Image Src
        $img_src = getCartItemImageSrc($item['image'] ?? '');
    ?>
        <tr>
            <td>
                <div class="d-flex align-items-center">
                    <img src="<?php echo htmlspecialchars($img_src, ENT_QUOTES, 'UTF-8'); ?>" 
                         alt="<?php echo htmlspecialchars($item['name'] ?? 'Product', ENT_QUOTES, 'UTF-8'); ?>"
                         class="rounded me-2 me-md-3 cart-img"
                         onerror="this.onerror=null; this.src='../assets/images/no-image.png';"
                         loading="lazy">
                    <span class="fw-bold text-wrap" style="max-width: 200px; font-size: 0.9rem;"><?php echo htmlspecialchars($item['name'] ?? 'Unknown'); ?></span>
                </div>
            </td>
            
            <td>â‚±<?php echo number_format($item['price'] ?? 0, 2); ?></td>
            
            <td>
                <form action="update_qty.php" method="POST" class="d-flex align-items-center">
                    <input type="hidden" name="key" value="<?php echo $key; ?>">
                    
                    <a href="updateCart.php?id=<?php echo $key; ?>&action=minus" class="btn btn-sm btn-outline-secondary px-2">-</a>
                    
                    <input type="number" name="qty" value="<?php echo $item['qty']; ?>" 
                           class="form-control form-control-sm mx-1 text-center" 
                           style="width: 55px;" 
                           min="1" max="<?php echo $max_stock; ?>" 
                           onchange="handleCartQtyChange(this, <?php echo $max_stock; ?>)">
                    
                    <a href="updateCart.php?id=<?php echo $key; ?>&action=plus" class="btn btn-sm btn-outline-secondary px-2">+</a>
                </form>
            </td>
            
            <td class="fw-bold text-primary">â‚±<?php echo number_format(((float)($item['price'] ?? 0) * (int)($item['qty'] ?? 0)), 2); ?></td>
            
            <td class="text-center">
                <a href="removeCart.php?id=<?php echo $key; ?>" class="btn btn-sm btn-danger"><i class="bi bi-x"></i></a>
            </td>
        </tr>
    <?php endforeach; ?>
</tbody>
                </table>
            </div>

            <div class="row justify-content-end mt-4">
                <div class="col-12 col-md-6 col-lg-4 text-end">
                    <h4 class="fs-5 fs-md-4">Order Total: <span class="text-primary">â‚±<?php echo number_format($total, 2); ?></span></h4>
                    <hr>
                    
                    <?php if ($total < 3000): ?>
                        <div class="alert alert-warning py-2 small text-start" role="alert">
                            <i class="bi bi-exclamation-triangle-fill"></i> Minimum order requirement of â‚±3,000.00 not met.
                        </div>
                    <?php endif; ?>

                    <a href="placeorder.php" class="btn btn-primary btn-lg w-100 mt-2 <?php echo ($total < 3000) ? 'disabled' : ''; ?>" <?php echo ($total < 3000) ? 'aria-disabled="true" style="pointer-events: none;"' : ''; ?>>
                        Proceed to Checkout
                    </a>
                    <a href="dashboard.php" class="btn btn-outline-secondary btn-sm w-100 mt-2">Back to Shopping</a>
                </div>
            </div>
        <?php else: ?>
            <div class="text-center py-5">
                <i class="bi bi-cart-x text-muted" style="font-size: 3.5rem;"></i>
                <p class="fs-5 text-muted mt-3">Your cart is currently empty.</p>
                <a href="dashboard.php" class="btn btn-primary mt-2">Back to Shopping</a>
            </div>
        <?php endif; ?>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function handleCartQtyChange(inputEl, maxStock) {
    const val = parseInt(inputEl.value, 10) || 1;
    if (val > maxStock) {
        inputEl.value = maxStock;
        showAppAlert('Exceeds available stock! Maximum available: ' + maxStock + '.', {
            title: 'Stock Limit Reached',
            type: 'warning',
            onClose: function () {
                if (inputEl.form) inputEl.form.submit();
            }
        });
        return;
    }
    if (inputEl.form) inputEl.form.submit();
}
</script>
<?php require_once __DIR__ . '/../includes/app_modal.php'; ?>
</body>
</html>