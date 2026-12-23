# Conformance test kit

Checks that a WordPress plugin follows the [integration standard](../docs/STANDARD.md). Run both parts before every release, by hand or in the plugin's CI. PHP 7.4 or later with sodium; nothing to install.

## 1. The files

```
php test-kit/check-files.php path/to/acme-widgets
```

Needs no WordPress. It checks that the SDK is there and unchanged, `cielo-license.json`, the header and the two lines in the main file, `uninstall.php`, `readme.txt`, that no other code calls the license server or reads the saved license, and that the features asked about with `cielo_license_allowed()` are the ones in `premium_features`.

"SDK is unchanged" compares with the SDK in this checkout, so use the kit of the same SDK version; with another version it only warns.

## 2. The behaviour, with a pretend store

```
php test-kit/play-store.php --wp=/path/to/wordpress --plugin=acme-widgets --test-site
```

Runs the plugin on a **test site** against a pretend store that plays 53 states: no license, free trials, valid, ended and revoked licenses, changed settings, a plugin the store stops, a store that closes or moves to another server, one that can't be reached, forged, foreign and old answers, a copied site and local sites. After each it checks which premium features work, and that opening a page or the License box calls no server. Last, it runs the plugin's `uninstall.php` and checks that the license is freed.

- **Only on a test site.** `uninstall.php` may delete the plugin's data; `--keep-data` skips it. The plugin's saved license is put back at the end.
- No request leaves the computer. The pretend store signs with a key made for the run, trusted only inside the kit's own PHP processes, so the plugin needs no test switch.

### Probes: does the plugin really obey?

Without help the kit sees only what the SDK answers. Add `cielo-license-probes.php` to the plugin's folder (leave it out of the release zip), or pass `--probes=<file>`. It returns one function per premium feature, saying whether the feature **works** right now, by using it the way the plugin does:

```php
<?php
return array(
	'export-pdf' => function () {
		$answer = rest_do_request( new WP_REST_Request( 'POST', '/acme/v1/export' ) );
		return 200 === $answer->get_status();
	},
);
```

A feature that is hidden but still runs fails here. Don't call `cielo_license_allowed()` in a probe: that only asks the SDK again.

## In CI

```yaml
- git clone --depth 1 https://github.com/qrussell/cielo-license-server.git /tmp/cielo
- php /tmp/cielo/test-kit/check-files.php acme-widgets
- php /tmp/cielo/test-kit/play-store.php --wp=/tmp/site --plugin=acme-widgets --test-site
```

Both exit with 1 when a check fails and 2 when they can't run.

## Not covered yet

Free trials, the 7-day window, the closing protocol and moving to a successor server: the kit plays them once the SDK has them (phase C). The kit does not check that core features are never gated, the License box's place in the plugin's own settings, or an update installed from a real release; those stay on the standard's checklist.
