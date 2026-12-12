<?php
require_once __DIR__ . '/functions.php';
require_login();

$allowedUnits = [];
$unitRes = $conn->query('SELECT unit_name FROM units ORDER BY unit_name ASC');
while ($unitRes && ($unitRow = $unitRes->fetch_assoc())) {
    $allowedUnits[] = $unitRow['unit_name'];
}
$userId = (int)$_SESSION['user_id'];
$role = $_SESSION['role'];
$supplierId = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;
$search = trim($_GET['search'] ?? '');
$unitFilter = trim($_GET['unit'] ?? '');
if (!in_array($unitFilter, $allowedUnits, true)) {
    $unitFilter = '';
}
$message = '';
$error = '';

if (!$supplierId) {
    $suppliers = get_user_suppliers($conn, $userId, $role);
    if ($suppliers && $suppliers->num_rows > 0) {
        $supplierId = (int)$suppliers->fetch_assoc()['id'];
    }
}

if ($supplierId && !user_can_access_supplier($conn, $userId, $role, $supplierId)) {
    die('Access denied');
}

if (isset($_POST['save_all_soh'])) {
    $sohValues = is_array($_POST['soh'] ?? null) ? $_POST['soh'] : [];
    $select = $conn->prepare('SELECT csoh, soh FROM products WHERE id=? LIMIT 1');
    $update = $conn->prepare('UPDATE products SET soh=?, op=? WHERE id=?');
    $conn->begin_transaction();
    foreach ($sohValues as $id => $value) {
        $id = (int)$id;
        if ($value === '' || !user_can_touch_product($conn, $userId, $role, $id)) continue;
        $soh = max((int)$value, 0);
        $select->bind_param('i', $id);
        $select->execute();
        $row = $select->get_result()->fetch_assoc();
        if (!$row || (int)$row['soh'] === $soh) continue;
        $po = max((int)$row['csoh'] - $soh, 0);
        $update->bind_param('iii', $soh, $po, $id);
        $update->execute();
    }
    $conn->commit();
    $redirectParams = ['supplier_id=' . $supplierId];
    if ($search !== '') $redirectParams[] = 'search=' . urlencode($search);
    if ($unitFilter !== '') $redirectParams[] = 'unit=' . urlencode($unitFilter);
    $redirectParams[] = 'msg=soh_updated';
    header('Location: products.php?' . implode('&', $redirectParams));
    exit;
}

if (isset($_POST['save_all_mos'])) {
    if (!is_admin()) die('Access denied');
    $mosValues = is_array($_POST['mos'] ?? null) ? $_POST['mos'] : [];
    $select = $conn->prepare('SELECT csoh, soh FROM products WHERE id=? LIMIT 1');
    $update = $conn->prepare('UPDATE products SET csoh=?, op=? WHERE id=?');
    $conn->begin_transaction();
    foreach ($mosValues as $id => $value) {
        $id = (int)$id;
        if ($value === '') continue;
        $mos = max((int)$value, 0);
        $select->bind_param('i', $id);
        $select->execute();
        $row = $select->get_result()->fetch_assoc();
        if (!$row || (int)$row['csoh'] === $mos) continue;
        $po = max($mos - (int)$row['soh'], 0);
        $update->bind_param('iii', $mos, $po, $id);
        $update->execute();
    }
    $conn->commit();
    $redirectParams = ['supplier_id=' . $supplierId];
    if ($search !== '') $redirectParams[] = 'search=' . urlencode($search);
    if ($unitFilter !== '') $redirectParams[] = 'unit=' . urlencode($unitFilter);
    $redirectParams[] = 'msg=mos_updated';
    header('Location: products.php?' . implode('&', $redirectParams));
    exit;
}

if (isset($_POST['update_soh'])) {
    $id = (int)($_POST['id'] ?? 0);
    $soh = max((int)($_POST['soh'] ?? 0), 0);

    if (!user_can_touch_product($conn, $userId, $role, $id)) {
        die('Access denied');
    }

    $stmt = $conn->prepare('SELECT supplier_id, csoh FROM products WHERE id=? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();
        $newSupplierId = (int)$row['supplier_id'];
        $mos = (int)$row['csoh'];
        $po = max($mos - $soh, 0);

        $update = $conn->prepare('UPDATE products SET soh=?, op=? WHERE id=?');
        $update->bind_param('iii', $soh, $po, $id);

        if ($update->execute()) {
            $redirectParams = ['supplier_id=' . $newSupplierId];
            if ($search !== '') {
                $redirectParams[] = 'search=' . urlencode($search);
            }
            if ($unitFilter !== '') {
                $redirectParams[] = 'unit=' . urlencode($unitFilter);
            }
            $redirectParams[] = 'msg=soh_updated';
            header('Location: products.php?' . implode('&', $redirectParams));
            exit;
        } else {
            $error = 'SOH update failed.';
        }
    }
}

$unitError = '';
if ((isset($_POST['add_unit']) || isset($_POST['edit_unit']) || isset($_POST['delete_unit'])) && !is_admin()) die('Access denied');

if (isset($_POST['delete_unit']) && is_admin()) {
    $delUnit = trim($_POST['old_unit'] ?? '');
    $stmt = $conn->prepare('SELECT COUNT(*) AS total FROM products WHERE unit=?');
    $stmt->bind_param('s', $delUnit);
    $stmt->execute();
    $inUse = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0);
    if ($inUse > 0) {
        $unitError = "Cannot delete '{$delUnit}': {$inUse} product(s) still use it. Change those products first.";
    } else {
        $stmt = $conn->prepare('DELETE FROM units WHERE unit_name=?');
        $stmt->bind_param('s', $delUnit);
        $stmt->execute();
        header('Location: products.php?supplier_id=' . $supplierId . '&msg=unit_deleted');
        exit;
    }
}

if (isset($_POST['add_unit']) && is_admin()) {
    $newUnit = strtolower(trim($_POST['unit_name'] ?? ''));
    if ($newUnit === '' || strlen($newUnit) > 20) {
        $unitError = 'Unit name is required (max 20 characters).';
    } elseif (in_array($newUnit, $allowedUnits, true)) {
        $unitError = 'That unit already exists.';
    } else {
        $stmt = $conn->prepare('INSERT INTO units(unit_name) VALUES(?)');
        $stmt->bind_param('s', $newUnit);
        if ($stmt->execute()) {
            header('Location: products.php?supplier_id=' . $supplierId . '&msg=unit_added');
            exit;
        }
        $unitError = 'Could not add unit.';
    }
}

if (isset($_POST['edit_unit']) && is_admin()) {
    $oldUnit = trim($_POST['old_unit'] ?? '');
    $newUnit = strtolower(trim($_POST['unit_name'] ?? ''));
    if (!in_array($oldUnit, $allowedUnits, true)) {
        $unitError = 'Unit not found.';
    } elseif ($newUnit === '' || strlen($newUnit) > 20) {
        $unitError = 'Unit name is required (max 20 characters).';
    } elseif ($newUnit !== $oldUnit && in_array($newUnit, $allowedUnits, true)) {
        $unitError = 'That unit already exists.';
    } else {
        $stmt = $conn->prepare('UPDATE units SET unit_name=? WHERE unit_name=?');
        $stmt->bind_param('ss', $newUnit, $oldUnit);
        $stmt->execute();
        $stmt = $conn->prepare('UPDATE products SET unit=? WHERE unit=?');
        $stmt->bind_param('ss', $newUnit, $oldUnit);
        $stmt->execute();
        header('Location: products.php?supplier_id=' . $supplierId . '&msg=unit_updated');
        exit;
    }
}

if (isset($_POST['save_product']) && !is_admin()) die('Access denied');
if (isset($_GET['delete_id']) && !is_admin()) die('Access denied');
if (isset($_GET['edit_id']) && !is_admin()) die('Access denied');

if (isset($_POST['save_product']) && is_admin()) {
    $editId = (int)($_POST['edit_id'] ?? 0);
    $supplierPost = (int)($_POST['supplier_id'] ?? 0);
    $productName = trim($_POST['product_name'] ?? '');
    $unit = trim($_POST['unit'] ?? '');
    $soh = max((int)($_POST['soh'] ?? 0), 0);
    $mos = max((int)($_POST['csoh'] ?? 0), 0);
    $unitPrice = max((float)($_POST['unit_price'] ?? 0), 0.0);

    if ($productName === '') {
        $error = 'Product name is required.';
    } elseif (!in_array($unit, $allowedUnits, true)) {
        $error = 'Please select a valid unit.';
    } elseif (!user_can_access_supplier($conn, $userId, $role, $supplierPost)) {
        $error = 'Invalid supplier selected.';
    } else {
        $po = max($mos - $soh, 0);

        if ($editId > 0) {
            $stmt = $conn->prepare('UPDATE products SET supplier_id=?, product_name=?, unit=?, soh=?, csoh=?, op=?, unit_price=? WHERE id=?');
            $stmt->bind_param('issiiidi', $supplierPost, $productName, $unit, $soh, $mos, $po, $unitPrice, $editId);
        } else {
            $stmt = $conn->prepare('INSERT INTO products(supplier_id, product_name, unit, soh, csoh, op, unit_price) VALUES(?, ?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('issiiid', $supplierPost, $productName, $unit, $soh, $mos, $po, $unitPrice);
        }

        if ($stmt->execute()) {
            header('Location: products.php?supplier_id=' . $supplierPost . '&msg=saved');
            exit;
        } else {
            $error = 'Save failed. Check your database import and try again.';
        }
    }
}

if (isset($_GET['delete_id']) && is_admin()) {
    $deleteId = (int)$_GET['delete_id'];
    $stmt = $conn->prepare('SELECT supplier_id FROM products WHERE id=? LIMIT 1');
    $stmt->bind_param('i', $deleteId);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result && $result->num_rows > 0) {
        $deleteProduct = $result->fetch_assoc();
        $redirectSupplierId = (int)$deleteProduct['supplier_id'];
        $deleteStmt = $conn->prepare('DELETE FROM products WHERE id=?');
        $deleteStmt->bind_param('i', $deleteId);
        $deleteStmt->execute();
        header('Location: products.php?supplier_id=' . $redirectSupplierId . '&msg=deleted');
        exit;
    }
    $error = 'Product not found.';
}

$editProduct = null;
if (isset($_GET['edit_id']) && is_admin()) {
    $editId = (int)$_GET['edit_id'];
    $stmt = $conn->prepare('SELECT * FROM products WHERE id=? LIMIT 1');
    $stmt->bind_param('i', $editId);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows > 0) {
        $editProduct = $result->fetch_assoc();
        $supplierId = (int)$editProduct['supplier_id'];
    }
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'saved') $message = 'Product saved.';
    if ($_GET['msg'] === 'deleted') $message = 'Product deleted.';
    if ($_GET['msg'] === 'soh_updated') $message = 'SOH updated.';
    if ($_GET['msg'] === 'mos_updated') $message = 'MOS updated.';
    if ($_GET['msg'] === 'unit_added') $message = 'Unit added.';
    if ($_GET['msg'] === 'unit_updated') $message = 'Unit updated.';
    if ($_GET['msg'] === 'unit_deleted') $message = 'Unit deleted.';
}

$supplierOptions = get_user_suppliers($conn, $userId, $role);

$productQuery = 'SELECT p.*, s.supplier_name FROM products p INNER JOIN suppliers s ON s.id = p.supplier_id WHERE p.supplier_id = ?';
$types = 'i';
if ($unitFilter !== '') {
    $productQuery .= ' AND p.unit = ?';
    $types .= 's';
}
if ($search !== '') {
    $productQuery .= ' AND p.product_name LIKE ?';
    $types .= 's';
    $like = '%' . $search . '%';
}
$productQuery .= ' ORDER BY p.product_name ASC';

$stmt = $conn->prepare($productQuery);
if ($unitFilter !== '' && $search !== '') {
    $stmt->bind_param($types, $supplierId, $unitFilter, $like);
} elseif ($unitFilter !== '') {
    $stmt->bind_param($types, $supplierId, $unitFilter);
} elseif ($search !== '') {
    $stmt->bind_param($types, $supplierId, $like);
} else {
    $stmt->bind_param($types, $supplierId);
}
$stmt->execute();
$products = $stmt->get_result();

$pageTitle = 'Products';
include __DIR__ . '/partials/header.php';
?>

<?php if ($message): ?><div class='pill page-message'><?= esc($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class='alert-box page-message'><?= esc($error) ?></div><?php endif; ?>

<?php if (is_admin()): ?>
<section class='card'>
  <div class='section-head'>
    <h2>Products</h2>
   
  </div>

  <div class='action-row'>
    <button type='button' class='btn btn-dark' onclick='openProductModal()'>Add Product</button>
    <button type='button' class='btn btn-dark' onclick='openUnitModal()'>Add / Edit Unit</button>
    <?php if ($editProduct): ?>
      <a class='btn btn-outline' href='products.php?supplier_id=<?= (int)$supplierId ?>'>Cancel Edit</a>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if (is_admin()): ?>
<div class='modal-overlay <?= $editProduct ? 'show' : '' ?>' id='productModalOverlay' onclick='closeProductModal()'></div>

<div class='modal-box <?= $editProduct ? 'show' : '' ?>' id='productModal'>
  <div class='modal-head'>
    <h2><?= $editProduct ? 'Edit Product' : 'Add Product' ?></h2>
    <button type='button' class='modal-close' onclick='closeProductModal()'>✕</button>
  </div>

  <form method='post' class='form-grid'>
    <input type='hidden' name='edit_id' value='<?= $editProduct ? (int)$editProduct['id'] : 0 ?>'>

    <div>
      <label class='field-label'>Supplier</label>
      <select name='supplier_id' required>
        <?php $formSuppliers = get_user_suppliers($conn, $userId, $role); while ($supplier = $formSuppliers->fetch_assoc()): ?>
          <option value='<?= (int)$supplier['id'] ?>' <?= ((int)$supplier['id'] === (int)($editProduct['supplier_id'] ?? $supplierId)) ? 'selected' : '' ?>>
            <?= esc($supplier['supplier_name']) ?>
          </option>
        <?php endwhile; ?>
      </select>
    </div>

    <div>
      <label class='field-label'>Product Name</label>
      <input type='text' name='product_name' value='<?= esc($editProduct['product_name'] ?? '') ?>' placeholder='Example: Basmati Rice' required>
    </div>

    <div>
      <label class='field-label'>Unit</label>
      <select name='unit' required>
        <option value=''>Select Unit</option>
        <?php foreach ($allowedUnits as $u): ?>
          <option value='<?= esc($u) ?>' <?= (($editProduct['unit'] ?? '') === $u) ? 'selected' : '' ?>><?= esc($u) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div>
      <label class='field-label'>SOH</label>
      <input type='number' name='soh' min='0' value='<?= esc($editProduct['soh'] ?? '0') ?>' placeholder='SOH example: stock on hand 12' required>
    </div>

    <div>
      <label class='field-label'>MOS</label>
      <input type='number' name='csoh' min='0' value='<?= esc($editProduct['csoh'] ?? '0') ?>' placeholder='MOS example: minimum operating stock 30' required>
    </div>

    <div>
      <label class='field-label'>PO</label>
      <input type='number' value='<?= $editProduct ? max((int)$editProduct['csoh'] - (int)$editProduct['soh'], 0) : 0 ?>' placeholder='PO auto calculated' readonly>
    </div>

    <div>
      <label class='field-label'>Unit Price ($)</label>
      <input type='number' name='unit_price' step='0.01' min='0' value='<?= esc(number_format((float)($editProduct['unit_price'] ?? 0), 2)) ?>' placeholder='e.g. 12.50 (used for spend analytics)'>
    </div>

    <div class='full helper-box'>
      MOS = Minimum operating stock. SOH = Stock on hand. PO = Purchase order = MOS - SOH. Unit Price is used to estimate reorder cost in Analytics.
    </div>

    <div class='full action-row'>
      <button class='btn btn-dark' name='save_product'><?= $editProduct ? 'Update Product' : 'Save Product' ?></button>
    </div>
  </form>
</div>

<div class='modal-overlay <?= $unitError ? 'show' : '' ?>' id='unitModalOverlay' onclick='closeUnitModal()'></div>

<div class='modal-box <?= $unitError ? 'show' : '' ?>' id='unitModal' style='max-height:85vh;overflow-y:auto;'>
  <div class='modal-head'>
    <h2>Add / Edit Unit</h2>
    <button type='button' class='modal-close' onclick='closeUnitModal()'>✕</button>
  </div>

  <?php if ($unitError): ?><div class='alert-box' style='margin-bottom:12px;'><?= esc($unitError) ?></div><?php endif; ?>

  <form method='post' class='form-grid'>
    <div class='full'>
      <label class='field-label'>New Unit</label>
      <input type='text' name='unit_name' maxlength='20' placeholder='Example: box, ltr, dozen' required>
    </div>
    <div class='full action-row'>
      <button class='btn btn-dark' name='add_unit'>Add Unit</button>
    </div>
  </form>

  <label class='field-label' style='display:block;margin-top:18px;'>Edit Existing Units</label>
  <?php foreach ($allowedUnits as $u): ?>
    <form method='post' style='display:flex;gap:8px;margin-top:8px;'>
      <input type='hidden' name='old_unit' value='<?= esc($u) ?>'>
      <input type='text' name='unit_name' value='<?= esc($u) ?>' maxlength='20' required style='flex:1;min-width:0;'>
      <button class='btn btn-outline' name='edit_unit'>Save</button>
      <button class='btn btn-danger' name='delete_unit' formnovalidate onclick="return confirm('Delete unit &quot;<?= esc($u) ?>&quot;?')">Delete</button>
    </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<section class='card search-card'>
  <div class='section-head compact-head'>
    <h2>Select Supplier</h2>
  </div>

  <form method='get' class='search-inline-form'>
    <select name='supplier_id' onchange='this.form.submit()' required>
      <?php while ($supplier = $supplierOptions->fetch_assoc()): ?>
        <option value='<?= (int)$supplier['id'] ?>' <?= (int)$supplier['id'] === (int)$supplierId ? 'selected' : '' ?>>
          <?= esc($supplier['supplier_name']) ?>
        </option>
      <?php endwhile; ?>
    </select>
    <?php if ($search !== ''): ?>
      <input type='hidden' name='search' value='<?= esc($search) ?>'>
    <?php endif; ?>
    <?php if ($unitFilter !== ''): ?>
      <input type='hidden' name='unit' value='<?= esc($unitFilter) ?>'>
    <?php endif; ?>
  
  </form>
</section>

<section class='card search-card'>
  <div class='section-head compact-head'>
   
  </div>

  <form method='get' class='search-inline-form search-inline-form-mobile'>
    <input type='hidden' name='supplier_id' value='<?= (int)$supplierId ?>'>
    <div class='search-field-wrap'>
      <input type='text' name='search' value='<?= esc($search) ?>' placeholder='Search product'>
    </div>
    <div class='search-action-bar'>
      <button class='btn btn-outline search-btn' type='submit'>Search</button>
      <a class='btn btn-outline search-btn' href='order_pdf.php?supplier_id=<?= (int)$supplierId ?>'>Download PO</a>
      <?php if ($search !== '' || $unitFilter !== ''): ?>
        <a class='btn btn-outline search-btn' href='products.php?supplier_id=<?= (int)$supplierId ?>'>Reset</a>
      <?php endif; ?>
    </div>
  </form>
</section>

<section class='card'>
  <div class='section-head soh-list-head'>
    <h2>Product List</h2>
    <?php if ($products->num_rows > 0): ?>
      <div class='bulk-edit-btns' id='bulkEditBtns'>
        <?php if (is_admin()): ?>
          <button type='button' class='btn btn-outline btn-small' onclick='toggleMosEdit(true)'>Edit MOS</button>
        <?php endif; ?>
        <button type='button' class='btn btn-dark btn-small' onclick='toggleSohEdit(true)'>Edit SOH</button>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($products->num_rows > 0): ?>
  <form method='post' id='sohBulkForm' class='soh-bulk' style='display:none'>
    <?php mysqli_data_seek($products, 0); while ($p = $products->fetch_assoc()): ?>
      <div class='soh-bulk-row' data-mos='<?= (int)$p['csoh'] ?>'>
        <div class='soh-bulk-info'>
          <div class='soh-bulk-name'><?= esc($p['product_name']) ?></div>
          <div class='soh-bulk-meta'>MOS <?= (int)$p['csoh'] ?> &middot; PO <strong class='soh-bulk-po'><?= (int)$p['op'] ?></strong> <?= esc($p['unit']) ?></div>
        </div>
        <div class='soh-bulk-control'>
          <input type='number' name='soh[<?= (int)$p['id'] ?>]' value='<?= (int)$p['soh'] ?>' data-orig='<?= (int)$p['soh'] ?>' min='0' step='1' inputmode='numeric' pattern='[0-9]*' class='qty-input' oninput='sohRowChanged(this)'>
        </div>
      </div>
    <?php endwhile; ?>
    <div class='soh-bulk-bar'>
      <span id='sohChangedCount'>No changes yet</span>
      <button type='button' class='btn btn-outline btn-small' onclick='toggleSohEdit(false)'>Cancel</button>
      <button type='submit' name='save_all_soh' class='btn btn-dark btn-small'>Save All</button>
    </div>
  </form>

  <?php if (is_admin()): ?>
  <form method='post' id='mosBulkForm' class='soh-bulk' style='display:none'>
    <?php mysqli_data_seek($products, 0); while ($p = $products->fetch_assoc()): ?>
      <div class='soh-bulk-row' data-soh='<?= (int)$p['soh'] ?>'>
        <div class='soh-bulk-info'>
          <div class='soh-bulk-name'><?= esc($p['product_name']) ?></div>
          <div class='soh-bulk-meta'>SOH <?= (int)$p['soh'] ?> &middot; PO <strong class='soh-bulk-po'><?= (int)$p['op'] ?></strong> <?= esc($p['unit']) ?></div>
        </div>
        <div class='soh-bulk-control'>
          <input type='number' name='mos[<?= (int)$p['id'] ?>]' value='<?= (int)$p['csoh'] ?>' data-orig='<?= (int)$p['csoh'] ?>' min='0' step='1' inputmode='numeric' pattern='[0-9]*' class='qty-input' oninput='mosRowChanged(this)'>
        </div>
      </div>
    <?php endwhile; ?>
    <div class='soh-bulk-bar'>
      <span id='mosChangedCount'>No changes yet</span>
      <button type='button' class='btn btn-outline btn-small' onclick='toggleMosEdit(false)'>Cancel</button>
      <button type='submit' name='save_all_mos' class='btn btn-dark btn-small'>Save All</button>
    </div>
  </form>
  <?php endif; ?>
  <?php endif; ?>

  <div id='sohReadView'>
  <div class='mobile-cards product-list-layout'>
    <?php $productNumber = 1; ?>
    <?php mysqli_data_seek($products, 0); while ($p = $products->fetch_assoc()): ?>
      <details class='store-card store-dropdown'>
        <summary class='store-summary'>
          <div class='store-top store-top-compact'>
            <div class='store-number'><?= $productNumber ?></div>
            <div class='store-main'>
              <div class='store-title'><?= esc($p['product_name']) ?></div>
            </div>
          </div>
        </summary>

        <div class='store-details'>
          <div class='store-subtitle'><?= esc($p['supplier_name']) ?></div>

          <div class='store-info-grid'>
            <div class='mini-box'>
              <span>SOH</span>
              <strong><?= (int)$p['soh'] ?></strong>
            </div>
            <div class='mini-box'>
              <span>MOS</span>
              <strong><?= (int)$p['csoh'] ?></strong>
            </div>
            <div class='mini-box'>
              <span>PO</span>
              <strong><?= (int)$p['op'] ?></strong>
            </div>
            <div class='mini-box'>
              <span>Unit</span>
              <strong><?= esc($p['unit']) ?></strong>
            </div>
          </div>

          <?php if (is_admin()): ?>
            <div class='action-row' style='margin-top:12px;'>
              <a class='btn btn-outline btn-small' href='products.php?supplier_id=<?= (int)$supplierId ?>&edit_id=<?= (int)$p['id'] ?>'>Edit</a>
              <a class='btn btn-danger btn-small' href='products.php?supplier_id=<?= (int)$supplierId ?>&delete_id=<?= (int)$p['id'] ?>' onclick="return confirm('Delete this product?')">Delete</a>
            </div>
          <?php endif; ?>
        </div>
      </details>
      <?php $productNumber++; ?>
    <?php endwhile; ?>
    <?php if ($productNumber === 1): ?>
      <div class='helper-box'>No products found for this supplier.</div>
    <?php endif; ?>
  </div>

  <div class='table-wrap'>
    <?php mysqli_data_seek($products, 0); ?>
    <table class='table reorder-table'>
      <thead>
        <tr>
          <th>No.</th>
          <th>Supplier</th>
          <th>Product Name</th>
          <th>Unit</th>
          <th>SOH</th>
          <th>MOS</th>
          <th>PO</th>
          <?php if (is_admin()): ?><th>Price</th><th>Action</th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php $tableNumber = 1; ?>
        <?php while ($p = $products->fetch_assoc()): ?>
          <tr>
            <td><?= $tableNumber ?></td>
            <td><?= esc($p['supplier_name']) ?></td>
            <td class='product-name-cell'><?= esc($p['product_name']) ?></td>
            <td><?= esc($p['unit']) ?></td>
            <td><strong><?= (int)$p['soh'] ?></strong></td>
            <td><?= (int)$p['csoh'] ?></td>
            <td><?= (int)$p['op'] ?></td>
            <?php if (is_admin()): ?>
              <td><?= (float)$p['unit_price'] > 0 ? '$' . number_format((float)$p['unit_price'], 2) : '<span style="color:#bbb">—</span>' ?></td>
              <td>
                <div class='action-row action-row-inline'>
                  <a class='btn btn-small btn-outline' href='products.php?supplier_id=<?= (int)$supplierId ?>&edit_id=<?= (int)$p['id'] ?>'>Edit</a>
                  <a class='btn btn-small btn-danger' href='products.php?supplier_id=<?= (int)$supplierId ?>&delete_id=<?= (int)$p['id'] ?>' onclick="return confirm('Delete this product?')">Delete</a>
                </div>
              </td>
            <?php endif; ?>
          </tr>
          <?php $tableNumber++; ?>
        <?php endwhile; ?>
        <?php if ($products->num_rows === 0): ?>
          <tr>
            <td colspan='<?= is_admin() ? 9 : 7 ?>'>No products found for this supplier.</td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
  </div>
</section>

<?php include __DIR__ . '/partials/footer.php'; ?>
