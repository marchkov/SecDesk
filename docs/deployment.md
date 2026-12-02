# Deployment

## Apache

```apache
<VirtualHost *:443>
    ServerName secdesk.example.local
    DocumentRoot /var/www/secdesk/public

    <Directory /var/www/secdesk/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

DocumentRoot **must** be `public/`. Repository-root / `config/` / `storage/` `.htaccess` denies are secondary only.

## Nginx

```nginx
server {
    listen 443 ssl;
    server_name secdesk.example.local;
    root /var/www/secdesk/public;
    index index.php;

    location / {
        try_files $uri /index.php?$query_string;
    }

    location ~ ^/(app|config|storage|database|tests|bin|vendor|lang)/ {
        deny all;
        return 404;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
}
```

## Production notes

- Force HTTPS; keep `security.cookie_secure=true` and `security.require_https=true` (fail closed — no silent cookie Secure downgrade)
- Trusted reverse proxies only via explicit `security.trusted_proxies` (and `trusted_proxy_headers`)
- Keep `app.debug=false`
- Restrict filesystem permissions on `config/config.php` and `storage/`
- Back up before schema upgrades

## Migration recovery

- Applied migration checksums are verified on every migrate; mismatches refuse to continue
- SQLite migrations run in a transaction and roll back on failure (not recorded as applied)
- MariaDB DDL may partially apply before failure; the version is **not** recorded — repair the schema manually, then retry
- Never delete production databases to “unstick” a failed migration
- Document the failed version, statements executed, and remediation before re-running `applyPending`
