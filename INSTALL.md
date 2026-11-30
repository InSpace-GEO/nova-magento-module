# Install and update NOVA for Magento

Use Composer in the CMS project. The build environment needs PHP 8.3 or compatible PHP 8.x, the cURL and Sodium extensions, and read access to the private repository. The delivery worker also needs access to the PHP CLI and persistent private storage.

```sh
composer config repositories.nova vcs https://github.com/InSpace-GEO/nova-magento-module
composer require "inspace/nova-magento-module:^1.0"
```

Configure GitHub read credentials in your build environment's Composer authentication store. Commit the project manifest and lockfile, then deploy using `composer install`. Run `bin/magento module:enable InSpace_Nova` on initial installation and `bin/magento setup:upgrade` during deployment. Include dependency injection compilation, static content deployment and cache refresh as required by the store’s deployment mode.

For future 1.x updates, run `composer update inspace/nova-magento-module` in the build environment. Review the lockfile changes, test a draft with the saved layout, and deploy through the same process. Preserve the CMS's NOVA private storage and encryption configuration across deployments.

## Install the release ZIP

Download the package ZIP and its matching `.sha256` file from [Releases](https://github.com/InSpace-GEO/nova-magento-module/releases), or ask your NOVA contact for both files. For 1.0.0, verify the download with `sha256sum -c nova-magento-module-1.0.0.zip.sha256`. Extract the ZIP into `packages/nova-magento-module` in your CMS project so that the package's `composer.json` is directly inside that directory.

From the project root, register the extracted package at its release version and install it:

```sh
composer config --json repositories.nova '{"type":"path","url":"packages/nova-magento-module","options":{"symlink":false,"versions":{"inspace/nova-magento-module":"1.0.0"}}}'
composer require "inspace/nova-magento-module:^1.0"
```

Enable the module and run the Magento deployment steps described above. Keep the extracted package available to subsequent builds. To update from another ZIP, replace its contents, set the new release version in the path repository and run `composer update inspace/nova-magento-module`.
