# zencure-pharma

## Products admin

The product list on the home page (`index.php`) is managed at **`/admin/`**.

- Product data: `data/products.seed.json` (shipped in git) until the first save
  in the admin, then `storage/products.json` (server only, git-ignored).
- Uploaded images: `uploads/products/` (server only, git-ignored).
- Because admin data is git-ignored, a Git deploy never overwrites the client's edits.

### First-time setup on the server

1. Open `https://zencurepharma.com.pk/admin/` and log in with the default login:
   username `admin`, password `admin123`.
2. You are taken straight to "Change login details". Choose your own username and
   password (min 10 characters). Do this immediately: the default is public.
3. The login is stored (hashed) in `storage/admin-user.json` (git-ignored, blocked by
   `storage/.htaccess`). Change it any time from **Account** in the admin.

**Forgot the password?** Delete `storage/admin-user.json` (Hostinger File Manager or
locally). The default login (`admin` / `admin123`) comes back and must be changed again.

### Deployment

See [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) for deploying to Hostinger.

### Tests

```
php tests/products_test.php
```
