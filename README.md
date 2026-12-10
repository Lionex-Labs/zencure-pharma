# zencure-pharma

## Products admin

The product list on the home page (`index.php`) is managed at **`/admin/`**.

- Product data: `data/products.seed.json` (shipped in git) until the first save
  in the admin, then `storage/products.json` (server only, git-ignored).
- Uploaded images: `uploads/products/` (server only, git-ignored).
- Because admin data is git-ignored, a Git deploy never overwrites the client's edits.

### First-time setup on the server

1. Open `https://zencurepharma.com.pk/admin/` and use the form to generate a password hash.
2. Create `includes/config.php` (Hostinger File Manager) with the snippet it shows
   (template: `includes/config.example.php`).
3. Reload `/admin/` and log in.

### Tests

```
php tests/products_test.php
```
