#!/bin/sh
set -eu
target=/app/app/code/InSpace/Nova
if [ -L "$target" ] && [ "$(readlink "$target")" = "/extension" ]; then
    unlink "$target"
fi
mkdir -p "$target"
# Older local installs copied this controller into the site.
if [ -f "$target/Controller/Adminhtml/Mapping/Draft.php" ]; then
    unlink "$target/Controller/Adminhtml/Mapping/Draft.php"
fi
cp -R /extension/Block /extension/Console /extension/bin /extension/Controller /extension/etc /extension/view "$target/"
cp /extension/CategoryDraftWriter.php /extension/CategoryAttributes.php /extension/CategoryExamples.php /extension/ServiceReadError.php "$target/"
cp -R /extension/dev/demo-storefront/frontend "$target/view/"
cp /extension/WaitingForOriginal.php /extension/DestinationOccupied.php /extension/ReportedPublicationFailure.php /extension/ReadyWake.php /extension/registration.php /extension/PublicationPolicy.php /extension/LayoutRules.php /extension/Connection.php /extension/DeliveryPage.php /extension/DeliveryPlan.php /extension/TemplateSync.php /extension/DeliveryWorker.php /extension/DraftDelivery.php /extension/DraftWriter.php /extension/ContentFields.php /extension/composer.json "$target/"

# Developer installations cache controller names independently of the config cache.
if [ -f /app/app/etc/env.php ]; then
    php -r 'require "/app/app/bootstrap.php";
$o=\Magento\Framework\App\Bootstrap::create(BP,$_SERVER)->getObjectManager();
$cache=$o->get(\Magento\Framework\App\Interception\Cache\CompiledConfig::class);
$cache->remove("app_action_list");'
fi
connection_interceptor=/app/generated/code/InSpace/Nova/Controller/Adminhtml/Mapping/Connection/Interceptor.php
if [ -f "$connection_interceptor" ] && ! grep -q 'UserFactory' "$connection_interceptor"; then
    unlink "$connection_interceptor"
fi

# Developer mode regenerates this interceptor when the controller signature changes.
interceptor=/app/generated/code/InSpace/Nova/Controller/Adminhtml/Mapping/Rule/Interceptor.php
if [ -f "$interceptor" ] && ! grep -q 'DraftWriter' "$interceptor"; then
    unlink "$interceptor"
fi

# Give browsers fresh Magento asset URLs when the local editor changes.
version_file=/app/pub/static/deployed_version.txt
checksum_file=/app/var/nova-editor-assets.sha256
if [ -f "$version_file" ]; then
    checksum=$(cd "$target" && find view/adminhtml -type f -exec sha256sum {} + | LC_ALL=C sort | sha256sum)
    if [ "$checksum" != "$(cat "$checksum_file" 2>/dev/null || true)" ]; then
        printf '%s' "$(date +%s%N)" > "$version_file"
        printf '%s\n' "$checksum" > "$checksum_file"
    fi
fi
