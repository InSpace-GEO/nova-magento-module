# Install and update NOVA for Magento

Use Composer in the CMS project. The build environment needs PHP 8.3 or compatible PHP 8.x, the cURL and Sodium extensions, and read access to the private repository. The delivery worker also needs access to the PHP CLI and persistent private storage.

```sh
composer config repositories.nova vcs https://github.com/InSpace-GEO/nova-magento-module
composer require "inspace/nova-magento-module:^1.0"
```

Configure GitHub read credentials in your build environment's Composer authentication store. Commit the project manifest and lockfile, then deploy using `composer install`. Run `bin/magento module:enable InSpace_Nova` on initial installation and `bin/magento setup:upgrade` during deployment. Include dependency injection compilation, static content deployment and cache refresh as required by the store’s deployment mode.

For future 1.x updates, run `composer update inspace/nova-magento-module` in the build environment. Review the lockfile changes, test a draft with the saved layout, and deploy through the same process. Preserve the CMS's NOVA private storage and encryption configuration across deployments.
