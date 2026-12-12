<?php
/**
 * Product catalogue + admin tests. Run with:  php tests/products_test.php
 * Uses a temporary directory; never touches the real storage/ or uploads/.
 */

declare(strict_types=1);

ob_start();
session_start();

require __DIR__ . '/../includes/admin.php';

$root = realpath(__DIR__ . '/..');
$tmp = sys_get_temp_dir() . '/zc-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/uploads', 0755, true);
zc_set_paths([
    'store' => $tmp . '/storage/products.json',
    'uploads' => $tmp . '/uploads',
    'uploads_url' => 'uploads/products',
]);

$failures = 0;
$count = 0;
function check(bool $cond, string $msg): void
{
    global $failures, $count;
    $count++;
    if (!$cond) {
        $failures++;
        fwrite(STDERR, "FAIL: $msg\n");
    }
}

// 1x1 PNG
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

/* ---- Seed catalogue -------------------------------------------------------- */
$seed = load_products();
check(count($seed) === 26, 'seed has 26 products, got ' . count($seed));
$names = array_column($seed, 'name');
foreach (['Meca', 'HS Forte', 'Karnova'] as $removed) {
    check(!in_array($removed, $names, true), "$removed is removed from the catalogue");
}
check(count(array_unique(array_column($seed, 'id'))) === count($seed), 'seed ids are unique');
foreach ($seed as $p) {
    check(isset(ZC_CATEGORIES[$p['category']]), "{$p['name']} has a valid category");
    check(is_file($root . '/' . $p['image']), "{$p['name']} image exists: {$p['image']}");
}
foreach (['meca.jpeg', 'hs-forte.jpeg', 'karnova.jpeg'] as $f) {
    check(!is_file($root . '/assets/' . $f), "assets/$f was deleted");
}

/* ---- Save / load ----------------------------------------------------------- */
$edited = $seed;
array_pop($edited);
save_products($edited);
check(is_file(zc_path('store')), 'save creates storage file');
check(count(load_products()) === 25, 'load reads saved catalogue instead of seed');
check(glob(dirname(zc_path('store')) . '/*.tmp') === [], 'no temp files left behind');

/* ---- Validation ------------------------------------------------------------ */
[, $errs] = validate_product_input(['name' => '', 'category' => 'bogus']);
check(count($errs) === 2, 'missing name and bad category are rejected');
[$clean, $errs] = validate_product_input([
    'name' => '  Newdrug ', 'category' => 'pain', 'strengths' => "10 mg\r\n\r\n 20 mg \n",
]);
check($errs === [], 'valid input passes');
check($clean['name'] === 'Newdrug', 'name trimmed');
check($clean['strengths'] === ['10 mg', '20 mg'], 'strengths split per line, blanks dropped');
check($clean['alt'] === 'Newdrug product pack', 'alt text defaults from name');
[, $errs] = validate_product_input(['name' => str_repeat('x', 81), 'category' => 'pain']);
check(count($errs) === 1, 'over-long name rejected');

check(unique_id($seed, 'Sprint') === 'sprint-2', 'duplicate names get a unique id');
check(unique_id($seed, 'New Drug!') === 'new-drug', 'ids are slugified');

/* ---- Rendering ------------------------------------------------------------- */
$html = render_products_section([
    ['id' => 'x', 'name' => '<script>alert(1)</script>', 'category' => 'pain', 'generic' => 'A & B',
     'strengths' => ['<b>5</b>'], 'description' => '"quoted"', 'image' => 'uploads/products/a.jpg', 'alt' => '" onerror="x'],
    ['id' => 'y', 'name' => 'NoImage', 'category' => 'anti-infectives', 'generic' => '', 'strengths' => [],
     'description' => '', 'image' => '', 'alt' => ''],
]);
check(!str_contains($html, '<script>'), 'product name is HTML-escaped');
check(!str_contains($html, '" onerror="'), 'alt attribute is escaped');
check(str_contains($html, 'A &amp; B'), 'generic is escaped');
check(str_contains($html, 'is-placeholder'), 'product without image gets placeholder tile');
check(substr_count($html, 'class="product-card"') === 2, 'renders one card per product');
check(str_contains($html, 'All products <span class="chip-count">2</span>'), 'All chip count');
check(!str_contains($html, 'data-filter="womens"'), 'empty categories get no chip');
check(strpos($html, 'NoImage') < strpos($html, 'alert(1)'), 'cards ordered by category');

/* ---- Home page ------------------------------------------------------------- */
zc_set_paths(['store' => $tmp . '/none/products.json']); // force seed
ob_start();
include $root . '/index.php';
$page = ob_get_clean();
zc_set_paths(['store' => $tmp . '/storage/products.json']);
check(str_starts_with($page, '<!DOCTYPE html>'), 'index.php starts with doctype');
check(substr_count($page, 'class="product-card"') === 26, 'home page renders 26 products');
foreach (['Meca', 'HS Forte', 'Karnova'] as $removed) {
    check(!str_contains($page, "<h3>$removed</h3>"), "home page no longer shows $removed");
}
check(str_contains($page, 'data-filter="nutrition" aria-pressed="false">Nutrition &amp; Support <span class="chip-count">4</span>'), 'nutrition chip count is 4');

/* ---- Image uploads --------------------------------------------------------- */
$copy = static fn ($from, $to) => copy($from, $to);
check(store_uploaded_image(['error' => UPLOAD_ERR_NO_FILE]) === [null, null], 'no file is not an error');

$fake = $tmp . '/evil.php';
file_put_contents($fake, '<?php echo 1;');
[$url, $err] = store_uploaded_image(['error' => UPLOAD_ERR_OK, 'tmp_name' => $fake, 'size' => 13], $copy);
check($url === null && $err !== null, 'non-image upload rejected');

$good = $tmp . '/good.upload';
file_put_contents($good, $png);
[$url, $err] = store_uploaded_image(['error' => UPLOAD_ERR_OK, 'tmp_name' => $good, 'size' => strlen($png), 'name' => 'x.php'], $copy);
check($err === null && $url !== null, 'PNG upload accepted');
check((bool) preg_match('#^uploads/products/[a-f0-9]{24}\.png$#', (string) $url), 'upload gets random name with real extension');
check(is_file($tmp . '/uploads/' . basename((string) $url)), 'uploaded file stored');

[$u, $err] = store_uploaded_image(['error' => UPLOAD_ERR_OK, 'tmp_name' => $good, 'size' => ZC_MAX_IMAGE_BYTES + 1], $copy);
check($u === null && str_contains((string) $err, 'too large'), 'oversize upload rejected');
[$u, $err] = store_uploaded_image(['error' => UPLOAD_ERR_INI_SIZE]);
check($u === null && $err !== null, 'server-side size limit reported');

/* ---- Image deletion -------------------------------------------------------- */
delete_uploaded_image('assets/sprint.jpeg');
check(is_file($root . '/assets/sprint.jpeg'), 'bundled assets are never deleted');
delete_uploaded_image('uploads/products/../../index.php');
check(is_file($root . '/index.php'), 'path traversal is ignored');
delete_uploaded_image($url);
check(!is_file($tmp . '/uploads/' . basename((string) $url)), 'uploaded image deleted');

/* ---- Auth ------------------------------------------------------------------ */
check(!is_file(admin_user_file()), 'no admin user file before first use');
$u = load_admin_user();
check($u['username'] === 'admin' && $u['must_change'] === true, 'default admin user is created and must change');
check(is_file(admin_user_file()), 'default admin user is stored in a file');
check(password_verify(ZC_DEFAULT_PASSWORD, $u['hash']) && $u['hash'] !== ZC_DEFAULT_PASSWORD, 'default password is stored hashed');

check(attempt_login('admin', 'wrong', '1.2.3.4') === 'Incorrect username or password.', 'wrong password rejected');
check(attempt_login('nobody', ZC_DEFAULT_PASSWORD, '1.2.3.4') === 'Incorrect username or password.', 'wrong username rejected');
check(empty($_SESSION['admin']), 'bad credentials do not log in');
check(attempt_login('admin', ZC_DEFAULT_PASSWORD, '1.2.3.4') === null, 'default login accepted');
check(!empty($_SESSION['admin']), 'default login logs in');
check(!login_locked('1.2.3.4'), 'successful login clears failures');

check(change_admin_credentials('wrong', 'boss', 'a-long-password', 'a-long-password') === 'Current password is incorrect.', 'change needs current password');
check(change_admin_credentials(ZC_DEFAULT_PASSWORD, 'b!', 'a-long-password', 'a-long-password') !== null, 'invalid username rejected');
check(change_admin_credentials(ZC_DEFAULT_PASSWORD, 'boss', 'short', 'short') !== null, 'short password rejected');
check(change_admin_credentials(ZC_DEFAULT_PASSWORD, 'boss', 'a-long-password', 'different-one') !== null, 'mismatched confirmation rejected');
check(load_admin_user()['must_change'] === true, 'failed changes leave the default login in place');
check(admin_logged_in(), 'logged in before password change');
$oldSession = $_SESSION;
check(change_admin_credentials(ZC_DEFAULT_PASSWORD, 'boss', 'correct horse', 'correct horse') === null, 'credentials changed');
check(admin_logged_in(), 'the session that changed the password stays logged in');
$newSession = $_SESSION;
$_SESSION = $oldSession;
check(!admin_logged_in(), 'old session is rejected after a password change');
$_SESSION = $newSession;
check(load_admin_user()['must_change'] === false && load_admin_user()['username'] === 'boss', 'new username saved, no longer forced to change');
$_SESSION = [];
check(attempt_login('admin', ZC_DEFAULT_PASSWORD, '1.2.3.4') !== null, 'default login stops working after change');
check(attempt_login('Boss', 'correct horse', '1.2.3.4') === null, 'new login works (username case-insensitive)');

$_SESSION = $newSession;
unlink(admin_user_file());
check(!admin_logged_in(), 'session is rejected after the login is reset');
check(load_admin_user()['username'] === 'admin' && load_admin_user()['must_change'], 'deleting the file resets to the default login');

file_put_contents(admin_user_file(), '{not json');
$threw = false;
try {
    load_admin_user();
} catch (RuntimeException $e) {
    $threw = true;
}
check($threw && file_get_contents(admin_user_file()) === '{not json', 'corrupt admin file is not overwritten with the default');
unlink(admin_user_file());

$_SESSION = [];
for ($i = 0; $i < ZC_MAX_LOGIN_ATTEMPTS; $i++) {
    attempt_login('admin', 'wrong', '5.6.7.8');
}
check(login_locked('5.6.7.8'), 'locked after max failed attempts');
check(str_contains((string) attempt_login('admin', ZC_DEFAULT_PASSWORD, '5.6.7.8'), 'Too many'), 'even right password refused while locked');
check(empty($_SESSION['admin']), 'locked client not logged in');
check(!login_locked('9.9.9.9'), 'lockout is per client');
check(!login_locked('5.6.7.8', time() + ZC_LOCKOUT_SECONDS), 'lockout expires');

$_SESSION['csrf'] = 'abc';
check(csrf_valid('abc') && !csrf_valid('abd') && !csrf_valid(null), 'CSRF token check');

/* ---- Cleanup --------------------------------------------------------------- */
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($tmp);

ob_end_flush();
echo $failures === 0 ? "OK — $count checks passed\n" : "$failures of $count checks FAILED\n";
exit($failures === 0 ? 0 : 1);
