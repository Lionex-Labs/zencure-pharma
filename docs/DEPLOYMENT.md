# Deploying zencurepharma.com.pk (PHP version)

The site used to be plain HTML. It is now **PHP**, because the home page product
list is read from a data file and can be edited from `/admin/`. Hostinger shared
hosting runs PHP out of the box, so the host does not change. What changes is:
PHP 8 must be on, two folders must be writable, and some data now lives only on
the server.

## 1. What the server needs

| Requirement | Why | Hostinger default |
|---|---|---|
| PHP **8.0 or newer** (8.2+ recommended) | code uses PHP 8 functions | set in hPanel → Advanced → PHP Configuration |
| PHP extensions `mbstring`, `json`, `session` | validation, admin login | on by default |
| Apache with `.htaccess` (`mod_rewrite`/`mod_alias`, `mod_headers`) | blocks private folders, redirects, caching | on |
| `upload_max_filesize` and `post_max_size` ≥ **6M** | product images up to 5 MB | 128M by default |
| Writable `storage/` and `uploads/products/` | admin saves data and images there | writable by default |

No database is used. Products are stored in a JSON file.

## 2. Where data lives (important)

| Path | In git? | What it is |
|---|---|---|
| `data/products.seed.json` | yes | catalogue shipped with the code |
| `storage/products.json` | **no** | live catalogue, created the first time someone saves in the admin |
| `storage/admin-user.json` | **no** | admin username + password hash |
| `uploads/products/` | **no** | images uploaded from the admin |

Rules that follow from this:

- A Git deploy **never overwrites** the client's admin edits, logins or uploaded images.
- Once anyone has saved in the admin, the site reads `storage/products.json`, **not**
  the seed. Products added to `data/products.seed.json` in code after that will
  **not** appear on the live site; add them through `/admin/` instead.
- Back up `storage/` and `uploads/products/` (see section 6). They exist only on the server.

## 3. First deployment on Hostinger (Git)

1. **hPanel → Websites → Manage → Advanced → PHP Configuration**: choose PHP 8.2 or newer. Save.
2. **hPanel → Advanced → Git**:
   - Repository: `git@github.com:Lionex-Labs/zencure-pharma.git`
   - Branch: `main`
   - Install path: leave empty (deploys into `public_html`).
   - The repo is private: copy the SSH key Hostinger shows into GitHub →
     repo **Settings → Deploy keys** (read-only) before clicking Create.
   - Hostinger only clones into an **empty** `public_html`. If the old static
     site is still there, back it up and empty the folder first.
3. Click **Deploy**.
4. Optional, auto-deploy on push: in the Git section enable **Auto Deployment**,
   copy the webhook URL, and add it in GitHub → **Settings → Webhooks**
   (content type `application/json`, push events).
5. Do the **first login** (section 5) straight away.

### Coming from the old static site

- `index.html` is gone; `index.php` is the home page. Old `/index.html` links
  301-redirect to `/`. If an old `index.html` was uploaded by hand (not via Git),
  delete it from `public_html` so it cannot be served by mistake.
- Every other URL (`/privacy.html`, `/terms.html`, `/assets/...`) is unchanged.

## 4. Updating the site later

Push or merge to `main`, then either wait for auto-deploy or click **Deploy** in
hPanel → Git. Nothing else is needed: no build step, no migrations.

The usual flow in this repo: work on `develop` → merge `develop` into `main` → deploy.

If Hostinger caches pages (LiteSpeed / CDN in hPanel), purge the cache after deploying.

## 5. First login to the admin

1. Open `https://zencurepharma.com.pk/admin/`.
2. Log in with the default `admin` / `admin123`.
3. You are sent straight to **Change login details**. Pick your own username and a
   password of at least 10 characters. Nothing else in the admin works until you do.
   The default is public, so do this right after the first deploy.

**Forgot the password?** Delete `storage/admin-user.json` with the hPanel File
Manager. The default login comes back and must be changed again. Products are not affected.

Note: `includes/config.example.php` is left over from an older login design and is
no longer used. You do not need to create `includes/config.php`.

## 6. Backups

Download these two folders from File Manager regularly (and before any big change):

- `public_html/storage/`
- `public_html/uploads/products/`

To restore, upload them back to the same place. Hostinger's own daily/weekly
backups also include them.

## 7. Check after every deploy

| Open | Expect |
|---|---|
| `https://zencurepharma.com.pk/` | home page with all products and images |
| `/index.html` | redirects to `/` |
| `/admin/` | login page (or product list if logged in) |
| `/admin` (no slash) | redirects to `/admin/` |
| `/includes/products.php` | **404 or 403**, never code or a blank page |
| `/data/products.seed.json` | **404** |
| `/storage/admin-user.json` | **404 or 403** |
| `/README.md`, `/docs/` | **404** |

If any of the private paths opens, `.htaccess` is not being applied: check that the
files were deployed and that the site runs on Apache/LiteSpeed (Hostinger does).

## 8. Troubleshooting

| Symptom | Likely cause / fix |
|---|---|
| Blank page or "500 error" | PHP version below 8.0 → raise it in PHP Configuration |
| PHP source shown as text | PHP is off for the site → re-select a PHP version in hPanel |
| Admin: "Could not save products" / "Upload folder is not writable" | set `storage/` and `uploads/products/` to permission 755 in File Manager |
| New products from code don't appear | the live catalogue is `storage/products.json` (section 2); add them in `/admin/` |
| Image upload "too large" | image over 5 MB; resize it, or raise `upload_max_filesize` |
| Logged out repeatedly | browser blocks cookies, or the site is opened on both `www.` and non-`www`; use one |
| Old page still showing after deploy | purge Hostinger cache and hard-refresh (Cmd/Ctrl+Shift+R) |

## 9. Running it locally

```bash
php -S localhost:8000
```

Then open `http://localhost:8000/` and `http://localhost:8000/admin/`.
Run the tests with `php tests/products_test.php`.
