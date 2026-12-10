<?php
/**
 * Product catalogue: storage, validation, image uploads and rendering.
 *
 * Data lives in two places:
 *   data/products.seed.json   tracked in git; the catalogue shipped with the site
 *   storage/products.json     NOT tracked; written by the admin panel
 *
 * The live catalogue is storage/products.json once the admin has saved at least
 * once; until then the seed is used. Keeping admin edits out of git means a
 * Hostinger Git deploy can never overwrite (or conflict with) the client's changes.
 */

declare(strict_types=1);

const ZC_ROOT = __DIR__ . '/..';

const ZC_CATEGORIES = [
    'anti-infectives' => 'Anti-Infectives',
    'pain' => 'Pain & Inflammation',
    'womens' => 'Women’s Health',
    'urology' => 'Urology & Bone',
    'nutrition' => 'Nutrition & Support',
];

/** Upload limits */
const ZC_MAX_IMAGE_BYTES = 5 * 1024 * 1024;
const ZC_IMAGE_TYPES = [
    IMAGETYPE_JPEG => 'jpg',
    IMAGETYPE_PNG => 'png',
    IMAGETYPE_WEBP => 'webp',
];

function &zc_paths(): array
{
    static $paths = [
        'seed' => ZC_ROOT . '/data/products.seed.json',
        'store' => ZC_ROOT . '/storage/products.json',
        'uploads' => ZC_ROOT . '/uploads/products',
        'uploads_url' => 'uploads/products',
        'config' => __DIR__ . '/config.php',
    ];
    return $paths;
}

/** Tests point the library at a temporary directory. */
function zc_set_paths(array $overrides): void
{
    $paths = &zc_paths();
    $paths = array_merge($paths, $overrides);
}

function zc_path(string $key): string
{
    return zc_paths()[$key];
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @return array<int, array<string, mixed>> */
function load_products(): array
{
    $file = is_file(zc_path('store')) ? zc_path('store') : zc_path('seed');
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? array_values($data) : [];
}

/** Atomic write so a half-written file can never take the product list down. */
function save_products(array $products): void
{
    $file = zc_path('store');
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Cannot create storage directory.');
    }
    $json = json_encode(array_values($products), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Could not save products.');
    }
}

function find_product(array $products, string $id): ?int
{
    foreach ($products as $i => $p) {
        if (($p['id'] ?? null) === $id) {
            return $i;
        }
    }
    return null;
}

function slugify(string $name): string
{
    $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-'));
    return $slug === '' ? 'product' : $slug;
}

function unique_id(array $products, string $name): string
{
    $base = slugify($name);
    $id = $base;
    $n = 2;
    while (find_product($products, $id) !== null) {
        $id = $base . '-' . $n++;
    }
    return $id;
}

/**
 * Validate admin form input.
 * @return array{0: array<string, mixed>, 1: array<int, string>} [clean fields, errors]
 */
function validate_product_input(array $in): array
{
    $clean = [
        'name' => trim((string) ($in['name'] ?? '')),
        'category' => (string) ($in['category'] ?? ''),
        'generic' => trim((string) ($in['generic'] ?? '')),
        'description' => trim((string) ($in['description'] ?? '')),
        'alt' => trim((string) ($in['alt'] ?? '')),
        'strengths' => array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($in['strengths'] ?? '')) ?: []),
            static fn ($s) => $s !== ''
        )),
    ];
    $errors = [];
    if ($clean['name'] === '') {
        $errors[] = 'Name is required.';
    }
    if (!isset(ZC_CATEGORIES[$clean['category']])) {
        $errors[] = 'Choose a valid category.';
    }
    foreach (['name' => 80, 'generic' => 160, 'description' => 600, 'alt' => 200] as $field => $max) {
        if (mb_strlen($clean[$field]) > $max) {
            $errors[] = ucfirst($field) . " must be $max characters or fewer.";
        }
    }
    if (count($clean['strengths']) > 8) {
        $errors[] = 'Use at most 8 strength / pack lines.';
    }
    if ($clean['alt'] === '' && $clean['name'] !== '') {
        $clean['alt'] = $clean['name'] . ' product pack';
    }
    return [$clean, $errors];
}

/**
 * Validate and store an uploaded image.
 * @param array $file one entry from $_FILES
 * @param callable|null $mover defaults to move_uploaded_file; tests inject copy()
 * @return array{0: ?string, 1: ?string} [relative URL or null, error or null]
 */
function store_uploaded_image(array $file, ?callable $mover = null): array
{
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return [null, 'Image is too large (max 5 MB).'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return [null, 'Image upload failed, please try again.'];
    }
    if (($file['size'] ?? 0) > ZC_MAX_IMAGE_BYTES || filesize($file['tmp_name']) > ZC_MAX_IMAGE_BYTES) {
        return [null, 'Image is too large (max 5 MB).'];
    }
    // Trust the file content, never the client-supplied name or MIME type.
    $info = @getimagesize($file['tmp_name']);
    if ($info === false || !isset(ZC_IMAGE_TYPES[$info[2]])) {
        return [null, 'Image must be a JPG, PNG or WebP file.'];
    }
    $dir = zc_path('uploads');
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return [null, 'Upload folder is not writable.'];
    }
    $name = bin2hex(random_bytes(12)) . '.' . ZC_IMAGE_TYPES[$info[2]];
    $mover = $mover ?? 'move_uploaded_file';
    if (!$mover($file['tmp_name'], $dir . '/' . $name)) {
        return [null, 'Could not save the image.'];
    }
    @chmod($dir . '/' . $name, 0644);
    return [zc_path('uploads_url') . '/' . $name, null];
}

/** Delete an image only if the admin uploaded it; bundled assets/ files are never touched. */
function delete_uploaded_image(?string $url): void
{
    $prefix = zc_path('uploads_url') . '/';
    if ($url === null || !str_starts_with($url, $prefix)) {
        return;
    }
    $base = basename($url);
    if (!preg_match('/^[a-f0-9]{24}\.(jpg|png|webp)$/', $base)) {
        return;
    }
    $path = zc_path('uploads') . '/' . $base;
    if (is_file($path)) {
        @unlink($path);
    }
}

/** Products in display order: grouped by category, keeping saved order within a category. */
function sorted_products(array $products): array
{
    $order = array_flip(array_keys(ZC_CATEGORIES));
    $indexed = [];
    foreach (array_values($products) as $i => $p) {
        $indexed[] = [$order[$p['category'] ?? ''] ?? PHP_INT_MAX, $i, $p];
    }
    usort($indexed, static fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return array_column($indexed, 2);
}

function render_filter_chips(array $products): string
{
    $counts = array_fill_keys(array_keys(ZC_CATEGORIES), 0);
    foreach ($products as $p) {
        if (isset($counts[$p['category'] ?? ''])) {
            $counts[$p['category']]++;
        }
    }
    $out = '<div class="filter-chips" role="group" aria-label="Filter products by category">' . "\n";
    $out .= '            <button type="button" class="chip is-active" data-filter="all" aria-pressed="true">All products <span class="chip-count">'
        . count($products) . "</span></button>\n";
    foreach (ZC_CATEGORIES as $key => $label) {
        if ($counts[$key] === 0) {
            continue;
        }
        $out .= '            <button type="button" class="chip" data-filter="' . h($key) . '" aria-pressed="false">'
            . h($label) . ' <span class="chip-count">' . $counts[$key] . "</span></button>\n";
    }
    return $out . '          </div>';
}

function render_product_card(array $p): string
{
    $cat = (string) ($p['category'] ?? '');
    $label = ZC_CATEGORIES[$cat] ?? '';
    $name = (string) ($p['name'] ?? '');
    $image = (string) ($p['image'] ?? '');

    $out = '            <article class="product-card" data-category="' . h($cat) . "\">\n";
    if ($image !== '') {
        $out .= "              <div class=\"product-image\">\n"
            . '                <img src="' . h($image) . '" alt="' . h((string) ($p['alt'] ?? $name)) . "\" loading=\"lazy\" decoding=\"async\" />\n"
            . "              </div>\n";
    } else {
        $out .= "              <div class=\"product-image is-placeholder\">\n"
            . '                <div class="placeholder-mark"><strong>' . h($name) . '</strong><span>' . h($label) . "</span></div>\n"
            . "              </div>\n";
    }
    $out .= "              <div class=\"product-body\">\n"
        . '                <p class="tag">' . h($label) . "</p>\n"
        . '                <h3>' . h($name) . "</h3>\n";
    if (($p['generic'] ?? '') !== '') {
        $out .= '                <p class="generic">' . h((string) $p['generic']) . "</p>\n";
    }
    if (!empty($p['strengths'])) {
        $out .= "                <ul class=\"strength-list\">\n";
        foreach ($p['strengths'] as $s) {
            $out .= '                <li>' . h((string) $s) . "</li>\n";
        }
        $out .= "                </ul>\n";
    }
    if (($p['description'] ?? '') !== '') {
        $out .= '                <p>' . h((string) $p['description']) . "</p>\n";
    }
    return $out . "              </div>\n            </article>\n";
}

/** Filter chips + product grid for the home page. */
function render_products_section(?array $products = null): string
{
    $products = sorted_products($products ?? load_products());
    $out = render_filter_chips($products) . "\n";
    $out .= '          <div class="product-grid" id="product-grid">' . "\n";
    foreach ($products as $p) {
        $out .= render_product_card($p);
    }
    return $out . '          </div>';
}
