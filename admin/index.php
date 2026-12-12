<?php
/**
 * Zencure product admin: log in, then add, edit or delete products (with images).
 * Changes are written to storage/products.json and show on the home page at once.
 */

declare(strict_types=1);

require __DIR__ . '/../includes/admin.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

// "/admin" (no trailing slash) breaks the session cookie and relative links: send it to "/admin/".
$reqPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($reqPath !== '' && substr($reqPath, -1) !== '/' && basename($reqPath) !== 'index.php') {
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $reqPath . '/' . ($qs === '' ? '' : '?' . $qs), true, 301);
    exit;
}

admin_start_session();

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? $_GET['action'] ?? 'list');
$errors = [];

function redirect_to(string $query = ''): void
{
    header('Location: ./' . ($query === '' ? '' : '?' . $query), true, 303);
    exit;
}

function flash(string $msg): void
{
    $_SESSION['flash'] = $msg;
}

/* ---- Login / logout -------------------------------------------------------- */
if (!admin_logged_in()) {
    if ($method === 'POST' && $action === 'login') {
        if (!csrf_valid($_POST['csrf'] ?? null)) {
            $errors[] = 'Your session expired, please try again.';
        } elseif (($err = attempt_login((string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''), $ip)) !== null) {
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
    $mustChange = load_admin_user()['must_change'];

    if ($method === 'POST' && $action === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirect_to();
    }

    if ($method === 'POST' && $action === 'account') {
        $err = change_admin_credentials(
            (string) ($_POST['current'] ?? ''),
            (string) ($_POST['username'] ?? ''),
            (string) ($_POST['new'] ?? ''),
            (string) ($_POST['confirm'] ?? '')
        );
        if ($err === null) {
            flash('Login details updated.');
            redirect_to();
        }
        $errors[] = $err;
        $view = 'account';
    } elseif ($mustChange || $action === 'account') {
        // Default login still in use: nothing else is reachable until it is changed.
        $view = 'account';
    }

    if (!isset($view) && $method === 'POST' && $action === 'delete') {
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

    if (!isset($view) && $method === 'POST' && $action === 'save') {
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
        <a href="?action=account">Account</a>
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

    <?php if ($view === 'account'): ?>
      <section class="card narrow">
        <h1>Change login details</h1>
        <?php if ($mustChange): ?>
          <p>You are using the default login. Choose your own username and password to continue.</p>
        <?php endif; ?>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
          <label>Current password <input type="password" name="current" required autocomplete="current-password" /></label>
          <label>Username <input name="username" value="<?= h((string) ($_POST['username'] ?? load_admin_user()['username'])) ?>" minlength="3" maxlength="32" required autocomplete="username" /></label>
          <label>New password <small>at least <?= ZC_MIN_PASSWORD_LENGTH ?> characters</small> <input type="password" name="new" minlength="<?= ZC_MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password" /></label>
          <label>Confirm new password <input type="password" name="confirm" minlength="<?= ZC_MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password" /></label>
          <button name="action" value="account" class="btn">Save login details</button>
          <?php if (!$mustChange): ?> <a href="./">Cancel</a><?php endif; ?>
        </form>
      </section>

    <?php elseif ($view === 'login'): ?>
      <section class="card narrow">
        <h1>Log in</h1>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
          <label>Username <input name="username" required autofocus autocomplete="username" /></label>
          <label>Password <input type="password" name="password" required autocomplete="current-password" /></label>
          <button name="action" value="login" class="btn">Log in</button>
        </form>
      </section>

    <?php elseif ($view === 'form'): ?>
      <section class="card">
        <p class="back"><a href="./">← All products</a></p>
        <h1><?= $form['id'] === '' ? 'Add product' : 'Edit ' . h($form['name']) ?></h1>
        <form method="post" enctype="multipart/form-data" class="product-form">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
          <input type="hidden" name="id" value="<?= h($form['id']) ?>" />
          <input type="hidden" name="MAX_FILE_SIZE" value="<?= ZC_MAX_IMAGE_BYTES ?>" />

          <div class="row-2">
            <label>Name * <input name="name" value="<?= h($form['name']) ?>" maxlength="80" required /></label>
            <label>Category *
              <select name="category" required>
                <option value="">Choose…</option>
                <?php foreach (ZC_CATEGORIES as $key => $label): ?>
                  <option value="<?= h($key) ?>" <?= $form['category'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          </div>
          <label>Generic / composition <input name="generic" value="<?= h($form['generic']) ?>" maxlength="160" /></label>
          <label>Strengths / pack sizes <small>one per line, e.g. “500 mg”</small>
            <textarea name="strengths" rows="3"><?= h(implode("\n", $form['strengths'])) ?></textarea>
          </label>
          <label>Description <textarea name="description" rows="4" maxlength="600"><?= h($form['description']) ?></textarea></label>

          <fieldset>
            <legend>Image</legend>
            <div class="image-field" data-image-field data-max-bytes="<?= ZC_MAX_IMAGE_BYTES ?>">
              <div class="image-preview<?= $form['image'] === '' ? ' is-empty' : '' ?>">
                <img data-preview src="<?= $form['image'] === '' ? '' : h(admin_img($form['image'])) ?>" alt=""<?= $form['image'] === '' ? ' hidden' : '' ?> />
                <span data-preview-empty<?= $form['image'] === '' ? '' : ' hidden' ?>>No image yet</span>
              </div>
              <div class="image-controls">
                <label class="dropzone" data-dropzone>
                  <input type="file" name="image" class="sr-only" accept="image/jpeg,image/png,image/webp" data-file />
                  <span class="dz-icon" aria-hidden="true">⇪</span>
                  <span class="dz-text">
                    <strong><?= $form['image'] !== '' ? 'Replace image' : 'Upload image' ?></strong>
                    <span>Click to choose, or drag a file here</span>
                    <small>JPG, PNG or WebP · max 5 MB</small>
                  </span>
                </label>
                <p class="file-chosen" data-file-name hidden></p>
                <p class="file-error" data-file-error role="alert" hidden></p>
                <?php if ($form['image'] !== ''): ?>
                  <label class="inline" data-remove-wrap><input type="checkbox" name="remove_image" value="1" data-remove /> Remove current image</label>
                <?php endif; ?>
              </div>
            </div>
            <label>Image description <small>for accessibility &amp; SEO</small> <input name="alt" value="<?= h($form['alt']) ?>" maxlength="200" /></label>
          </fieldset>

          <div class="form-actions">
            <button name="action" value="save" class="btn"><?= $form['id'] === '' ? 'Add product' : 'Save changes' ?></button>
            <a class="btn btn-ghost" href="./">Cancel</a>
          </div>
        </form>
      </section>

    <?php else: ?>
      <section class="card">
        <div class="head">
          <h1>Products <span class="count"><?= count($products) ?></span></h1>
          <a class="btn" href="?action=add">+ Add product</a>
        </div>
        <div class="toolbar" data-toolbar hidden>
          <input type="search" class="search" placeholder="Search by name or composition…" aria-label="Search products" data-search autocomplete="off" />
          <select aria-label="Filter by category" data-category-filter>
            <option value="">All categories</option>
            <?php foreach (ZC_CATEGORIES as $key => $label): ?>
              <option value="<?= h($key) ?>"><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="result-count" data-result-count aria-live="polite"></span>
        </div>
        <table>
          <thead><tr><th></th><th>Name</th><th>Category</th><th></th></tr></thead>
          <tbody>
            <?php foreach (sorted_products($products) as $p): ?>
              <tr data-row data-category="<?= h($p['category'] ?? '') ?>" data-text="<?= h(mb_strtolower(($p['name'] ?? '') . ' ' . ($p['generic'] ?? '') . ' ' . implode(' ', $p['strengths'] ?? []))) ?>">
                <td class="thumb"><?php if (($p['image'] ?? '') !== ''): ?><img src="<?= h(admin_img($p['image'])) ?>" alt="" loading="lazy" /><?php else: ?><span class="thumb-empty" aria-hidden="true"></span><?php endif; ?></td>
                <td><strong><?= h($p['name']) ?></strong><br /><small><?= h($p['generic'] ?? '') ?></small></td>
                <td><span class="badge"><?= h(ZC_CATEGORIES[$p['category']] ?? $p['category']) ?></span></td>
                <td class="actions">
                  <a class="btn-sm" href="?action=edit&amp;id=<?= urlencode($p['id']) ?>">Edit</a>
                  <form method="post" onsubmit="return confirm(<?= h(json_encode('Delete ' . $p['name'] . '? This cannot be undone.')) ?>);">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>" />
                    <input type="hidden" name="id" value="<?= h($p['id']) ?>" />
                    <button name="action" value="delete" class="btn-sm btn-danger">Delete</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <p class="empty" data-empty hidden>No products match your search.</p>
      </section>
    <?php endif; ?>
  </main>
  <script src="admin.js" defer></script>
</body>
</html>
