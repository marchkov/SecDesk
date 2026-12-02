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

- Force HTTPS; keep `security.cookie_secure=true`
- Keep `app.debug=false`
- Restrict filesystem permissions on `config/config.php` and `storage/`
- Back up before schema upgrades
