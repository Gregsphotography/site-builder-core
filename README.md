# Site Builder Core

MIT-licensed Laravel Site Builder package. PHP ^8.5 / Laravel ^13.46. The optional editor uses Filament ^5.12.1 / Livewire ^4.4.9. Later Laravel majors are not yet supported.

This 0.5.0-rc.7 source is prepared for release review. Public availability is not implied by this file. After the aligned packages are indexed:

```sh
composer require gregsphotography/site-builder-core:0.5.0-rc.7
```

Install matching core/components explicitly for the standard public profile; core/filament supports a custom editor without components.

See [installation](docs/installation.md), [upgrade](docs/upgrade.md), [development](CONTRIBUTING.md), [support](docs/support.md) and [notices](THIRD_PARTY_NOTICES.md).

Content identifiers, SiteBuilder PHP namespaces, database tables and existing publications remain stable across the vendor-name change. Provider boot does not install schema, create accounts or publish content.

## Site Builder 0.5.0-rc.7

- **Core** — `site-builder:doctor` can read the ownership manifest when a Forge release links to its site's shared storage. Setup plans, locks and writes retain the existing symlink restrictions.
- **Routing** — For an installed root fallback, the doctor checks the sitemap, locale roots, page URLs and redirect sources against Laravel's route table. It flags paths claimed by the host without dispatching requests.
- **Manual integration** — Hosts using manual registration and existing authorization can register a read-only `installation.manual-actions` probe with `SetupRegistry` to verify their setup.
- **Filament** — Fixed the Create header and Create footer buttons on the Appearance page.
- **Components** — Updated the Core requirement to keep the three packages aligned.

## Upgrading from RC.6

No new migrations or content changes are required. Keep the packages you use at the same version. For a site with all three packages, run this in a development checkout.

```sh
composer require gregsphotography/site-builder-core:0.5.0-rc.7 gregsphotography/site-builder-components:0.5.0-rc.7 gregsphotography/site-builder-filament:0.5.0-rc.7 --with-all-dependencies
php artisan site-builder:doctor --json
```

Review and commit the lockfile. Rebuild cached views when deploying the Filament update. The diagnostic is read-only and does not repair paths or change permissions.

## Additional steps when upgrading from before RC.6

RC.6 introduced shared site appearance, optional WebP optimisation and more predictable editing. The appearance review handles page headers and footers separately and blocks a return to an unavailable original layout or region. The Design panel identifies inherited themes. Replacing a sample image clears its example sizes and sources while keeping custom entries. Album publication and rendering now batch media lookups.

Use PHP 8.5 or later in the 8.x line and Laravel 13.46 or later in the 13.x line. The editor requires Filament 5.12.1 or later in the 5.x line and Livewire 4.4.9 or later in the 4.x line. Keep the packages you use on the same prerelease. For a site using all three, run this in a development checkout.

```sh
composer require gregsphotography/site-builder-core:0.5.0-rc.7 gregsphotography/site-builder-components:0.5.0-rc.7 gregsphotography/site-builder-filament:0.5.0-rc.7 --with-all-dependencies
php artisan site-builder:install
```

- **Standard components** — Run `php artisan site-builder:components-install` to refresh assets. Add `--media` if you use the local media library or albums. WebP optimisation is optional and needs Imagick with WebP support.
- **Site appearance** — To opt in, run `php artisan site-builder:appearance-install` and register a policy for `SiteBuilder\Core\Appearance\SiteAppearance` with `viewAny`, `update`, `publish` and `restore` abilities. Keep page and shared-part permissions in place. If using native backup with appearance data, enable both `site-builder.site_parts.exchange` and `site-builder.appearance.exchange` and restore into an empty compatible installation.
- **Deployment** — Review and commit the dependency locks, published migrations and assets. Back up site data and media before deployment. Apply migrations with `php artisan migrate` and refresh editor assets with `php artisan filament:assets` where installed. Clear stale caches and restart long-running workers.

Installing the schema leaves the current appearance unchanged. Preview and publish the site appearance explicitly. Approve only the shared regions you want to adopt. A page can keep its local footer while following the shared header, or the reverse.

See [practical blocks, filtering and media](docs/practical-blocks.md) and [optional enquiry forms](docs/forms.md) for the composition release. See [dynamic content, search and interactive components](docs/dynamic-content.md) for this release.
