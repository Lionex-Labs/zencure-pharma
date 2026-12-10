<?php
/**
 * Copy this file to includes/config.php on the server (it is git-ignored, so
 * deployments never overwrite it) and paste in your password hash.
 *
 * To get a hash: open /admin/ in the browser before config.php exists and use
 * the "Generate password hash" form, or run:
 *   php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
 */
return [
    'admin_password_hash' => '',
];
