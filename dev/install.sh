#!/bin/sh
set -eu
cd /app
composer install --no-interaction --prefer-dist --no-dev
sh /extension/dev/sync-module.sh
php bin/magento setup:install --base-url=http://127.0.0.1:18753/ --db-host=db --db-name=magento --db-user=magento --db-password=local-preview-only --admin-firstname=NOVA --admin-lastname=Editor --admin-email=editor@example.test --admin-user=editor --admin-password="$NOVA_LOCAL_PASSWORD" --backend-frontname=admin_nova --search-engine=opensearch --opensearch-host=search --opensearch-port=9200
php bin/magento deploy:mode:set developer
php bin/magento cache:flush
chown -R application:application var generated pub/static pub/media app/etc
sh /extension/dev/web.sh
su -s /bin/sh application -c 'php /extension/dev/example.php'
su -s /bin/sh application -c 'php /extension/dev/demo-catalog.php && php bin/magento indexer:reindex catalog_category_product catalog_product_category catalogsearch_fulltext'
