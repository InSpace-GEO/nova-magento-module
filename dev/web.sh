#!/bin/sh
set -eu
cd /app
sed 's/fastcgi_pass   fastcgi_backend;/fastcgi_pass   php;/g' nginx.conf.sample > /opt/docker/etc/nginx/magento.conf
cat > /opt/docker/etc/nginx/vhost.conf <<'NGINX'
server {
    listen 80 default_server;
    server_name localhost;
    set $MAGE_ROOT /app;
    include /opt/docker/etc/nginx/magento.conf;
}
NGINX
nginx -t
nginx -s reload
