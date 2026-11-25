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
cp -R /extension/Block /extension/Console /extension/Controller /extension/etc /extension/view "$target/"
cp /extension/registration.php /extension/PublicationPolicy.php /extension/LayoutRules.php /extension/composer.json "$target/"
