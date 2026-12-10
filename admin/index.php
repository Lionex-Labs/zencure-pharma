<?php
/**
 * Zencure product admin: log in, then add, edit or delete products (with images).
 * Changes are written to storage/products.json and show on the home page at once.
 */

declare(strict_types=1);

require __DIR__ . '/../includes/admin.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

admin_start_session();

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? $_GET['action'] ?? 'list');
$errors = [];
$generatedHash = null;

function redirect_to(string $query = ''): void
{
    header('Location: ./' . ($query === '' ? '' : '?' . $query), true, 303);
    exit;
}

function flash(string $msg): void
{
    $_SESSION['flash'] = $msg;
}

/* ---- Not configured: offer a hash generator (stores nothing) -------------- */
if (admin_password_hash() === null) {
    if ($method === 'POST' && $action === 'hash') {
        $pw = (string) ($_POST['password'] ?? '');
        if (strlen($pw) < 10) {
            $errors[] = 'Use at least 10 characters.';
        } else {
            $generatedHash = password_hash($pw, PASSWORD_DEFAULT);
        }
    }
    $view = 'setup';
}
/* ---- Login / logout -------------------------------------------------------- */
elseif (!admin_logged_in()) {
    if ($method === 'POST' && $action === 'login') {
        if (!csrf_valid($_POST['csrf'] ?? null)) {
            $errors[] = 'Your session expired, please try again.';
        } elseif (($err = attempt_login((string) ($_POST['password'] ?? ''), $ip)) !== null) {
            $errors[] = $err;
        } else {
            redirect_to();
        }
    }
    $view = 'login';
} else {
    if ($method === 'POST' && !csrf_valid($_POST['csrf'] ?? null)) {
        flash('Your session expired, please try again.');
        redirect_to();
    }

    $products = load_products();

    if ($method === 'POST' && $action === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirect_to();
    }

    if ($method === 'POST' && $action === 'delete') {
        $i = find_product($products, (string) ($_POST['id'] ?? ''));
        if ($i !== null) {
            $removed = $products[$i];
            array_splice($products, $i, 1);
            save_products($products);
            delete_uploaded_image($removed['image'] ?? null);
            flash('Deleted “' . $removed['name'] . '”.');
        }
        redirect_to();
    }

    if ($method === 'POST' && $action === 'save') {
        $id = (string) ($_POST['id'] ?? '');
        $index = $id === '' ? null : find_product($products, $id);
        if ($id !== '' && $index === null) {
            flash('That product no longer exists.');
            redirect_to();
        }
        [$clean, $errors] = validate_product_input($_POST);
        $existing = $index === null ? null : $products[$index];
        $newImage = null;
        if (!$errors) {
            [$newImage, $imgErr] = store_uploaded_image($_FILES['image'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
            if ($imgErr !== null) {
                $errors[] = $imgErr;
            }
        }
        $removeImage = !empty($_POST['remove_image']);
        if (!$errors) {
            $oldImage = $existing['image'] ?? '';
            $image = $newImage ?? ($removeImage ? '' : $oldImage);
            $product = ['id' => $existing['id'] ?? unique_id($products, $clean['name'])] + $clean + ['image' => $image];
            // Keep field order tidy in the JSON file.
            $product = [
                'id' => $product['id'],
                'name' => $product['name'],
                'category' => $product['category'],
                'generic' => $product['generic'],
                'strengths' => $product['strengths'],
                'description' => $product['description'],
                'image' => $product['image'],
                'alt' => $product['alt'],
            ];
            if ($index === null) {
                $products[] = $product;
            } else {
                $products[$index] = $product;
            }
            save_products($products);
            if ($oldImage !== '' && $oldImage !== $image) {
                delete_uploaded_image($oldImage);
            }
            flash(($index === null ? 'Added “' : 'Saved “') . $product['name'] . '”.');
            redirect_to();
        }
        // Re-show the form with what was typed.
        $form = $clean + ['id' => $id, 'image' => $existing['image'] ?? ''];
        $view = 'form';
    }

    if (!isset($view)) {
        if ($action === 'edit') {
            $i = find_product($products, (string) ($_GET['id'] ?? ''));
            if ($i === null) {
                redirect_to();
            }
            $form = $products[$i];
            $view = 'form';
        } elseif ($action === 'add') {
            $form = ['id' => '', 'name' => '', 'category' => '', 'generic' => '', 'strengths' => [], 'description' => '', 'image' => '', 'alt' => ''];
            $view = 'form';
        } else {
            $view = 'list';
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$csrf = session_status() === PHP_SESSION_ACTIVE ? csrf_token() : '';

/** Admin pages live one level down, so site-relative image paths need ../ */
function admin_img(string $src): string
{
    return preg_match('#^(https?:)?//#', $src) ? $src : '../' . ltrim($src, '/');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Products admin · Zencure</title>
  <link rel="icon" href="../favicon.ico" sizes="any" />
  <link rel="stylesheet" href="admin.css" />
</head>
<body>
  <header class="bar">
    <strong>Zencure · Products admin</strong>
    <?php if (admin_logged_in()): ?>
      <nav>
        <a href="../#products" target="_blank" rel="noopener">View site ↗</a>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
          <button name="action" value="logout" class="link">Log out</button>
        </form>
      </nav>
    <?php endif; ?>
  </header>

  <main class="wrap">
    <?php if ($flash): ?><p class="notice"><?= h($flash) ?></p><?php endif; ?>
    <?php if ($errors): ?>
      <div class="errors" role="alert"><?php foreach ($errors as $e): ?><p><?= h($e) ?></p><?php endforeach; ?></div>
    <?php endif; ?>

    <?php if ($view === 'setup'): ?>
      <section class="card narrow">
        <h1>Set up the admin password</h1>
        <p>The admin panel is not configured yet. Choose a password and generate its hash below
          (nothing is saved by this form).</p>
        <form method="post">
          <label>New password <input type="password" name="password" minlength="10" required autocomplete="new-password" /></label>
          <button name="action" value="hash" class="btn">Generate password hash</button>
        </form>
        <?php if ($generatedHash): ?>
          <p>Now create the file <code>includes/config.php</code> on the server (e.g. in Hostinger File Manager) with:</p>
          <pre>&lt;?php
return [
    'admin_password_hash' =&gt; '<?= h($generatedHash) ?>',
];</pre>
          <p>Then reload this page and log in with the password you chose.</p>
        <?php endif; ?>
      </section>

    <?php elseif ($view === 'login'): ?>
      <section class="card narrow">
        <h1>Log in</h1>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
          <label>Password <input type="password" name="password" required autofocus autocomplete="current-password" /></label>
          <button name="action" value="login" class="btn">Log in</button>
        </form>
      </section>

    <?php elseif ($view === 'form'): ?>
      <section class="card">
        <p><a href="./">← All products</a></p>
        <h1><?= $form['id'] === '' ? 'Add product' : 'Edit ' . h($form['name']) ?></h1>
        <form method="post" enctype="multipart/form-data" class="product-form">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
          <input type="hidden" name="id" value="<?= h($form['id']) ?>" />
          <input type="hidden" name="MAX_FILE_SIZE" value="<?= ZC_MAX_IMAGE_BYTES ?>" />

          <label>Name * <input name="name" value="<?= h($form['name']) ?>" maxlength="80" required /></label>
          <label>Category *
            <select name="category" required>
              <option value="">Choose…</option>
              <?php foreach (ZC_CATEGORIES as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $form['category'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Generic / composition <input name="generic" value="<?= h($form['generic']) ?>" maxlength="160" /></label>
          <label>Strengths / pack sizes <small>one per line, e.g. “500 mg”</small>
            <textarea name="strengths" rows="3"><?= h(implode("\n", $form['strengths'])) ?></textarea>
          </label>
          <label>Description <textarea name="description" rows="4" maxlength="600"><?= h($form['description']) ?></textarea></label>

          <fieldset>
            <legend>Image</legend>
            <?php if ($form['image'] !== ''): ?>
              <img class="preview" src="<?= h(admin_img($form['image'])) ?>" alt="" />
              <label class="inline"><input type="checkbox" name="remove_image" value="1" /> Remove current image</label>
            <?php endif; ?>
            <label><?= $form['image'] !== '' ? 'Replace with' : 'Upload' ?> (JPG, PNG or WebP, max 5 MB)
              <input type="file" name="image" accept="image/jpeg,image/png,image/webp" />
            </label>
            <label>Image description (for accessibility &amp; SEO) <input name="alt" value="<?= h($form['alt']) ?>" maxlength="200" /></label>
          </fieldset>

          <button name="action" value="save" class="btn"><?= $form['id'] === '' ? 'Add product' : 'Save changes' ?></button>
        </form>
      </section>

    <?php else: ?>
      <section class="card">
        <div class="head">
          <h1>Products <span class="count"><?= count($products) ?></span></h1>
          <a class="btn" href="?action=add">+ Add product</a>
        </div>
        <table>
          <thead><tr><th></th><th>Name</th><th>Category</th><th></th></tr></thead>
          <tbody>
            <?php foreach (sorted_products($products) as $p): ?>
              <tr>
                <td class="thumb"><?php if (($p['image'] ?? '') !== ''): ?><img src="<?= h(admin_img($p['image'])) ?>" alt="" loading="lazy" /><?php endif; ?></td>
                <td><strong><?= h($p['name']) ?></strong><br /><small><?= h($p['generic'] ?? '') ?></small></td>
                <td><?= h(ZC_CATEGORIES[$p['category']] ?? $p['category']) ?></td>
                <td class="actions">
                  <a href="?action=edit&amp;id=<?= urlencode($p['id']) ?>">Edit</a>
                  <form method="post" onsubmit="return confirm(<?= h(json_encode('Delete ' . $p['name'] . '? This cannot be undone.')) ?>);">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
                    <input type="hidden" name="id" value="<?= h($p['id']) ?>" />
                    <button name="action" value="delete" class="link danger">Delete</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>
