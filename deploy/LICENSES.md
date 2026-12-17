# Licenses and updates

Works like WP Rocket. The code stays in this private repository. Our own site
runs **Rhythm Speed Optimizer Licenses** (`server/`), which holds the finished
zips and one license key per client site. Client sites ask it for updates.

A missing or switched-off license only stops updates. The plugin keeps working.

## One-time setup

1. On rhythmco.com: Plugins → Add Plugin → Upload →
   `rhythm-speed-optimizer-licenses.zip`, activate. It appears as
   **Optimizer Licenses** in the menu.
   Using another site instead? Change `SERVER` in `src/Update/License.php`
   before building.
2. Optional but better: keep the zips outside the web root with
   `define( 'RSOL_RELEASES_DIR', '/path/outside/public/rsol' );`.
3. **Sites**: add the test sites with "These are test sites" ticked, then
   paste all client domains, one per line.
4. **Versions**: upload `rc-rocket-0.13.0.zip`.
5. Test sites: press **Download plugin** next to the site and upload that zip
   there (Plugins → Add Plugin → Upload → "Replace current with uploaded").
   Never delete the old plugin first: that wipes its settings. Keep
   "Get test versions early" ticked there.
6. When they are fine: **Versions → Release to all sites**.
7. **Set up existing sites → Open setup**, then install the setup zip on the
   client sites (HQ can install it on many at once from the link). Each site
   gets its own key and sees the update in Dashboard → Updates. The helper
   removes itself afterwards.

## Every release after that

1. Raise the version in `rc-rocket.php` (header and constant), and add it to
   the changelog and `Stable tag` in `readme.txt`.
2. Build the zip, either way:
   - push a `vX.Y.Z` tag, and download `rc-rocket-X.Y.Z.zip` from the release
     (not "Source code"), or
   - run `./deploy/release.sh`, which needs no GitHub Actions.
3. **Versions → Upload**. Only test sites are offered it.
4. Check the test sites, then **Release to all sites**.

Sites ask at most every 6 hours. Dashboard → Updates → Check again asks now.

## A new client site

Add its domain under **Sites**, press **Download plugin**, upload that zip to
the site. The key is already inside.

## What a key covers

Its own domain, its subdomains, and staging copies on the hosts listed in
`Licenses::STAGING_HOSTS` (Kinsta, WP Engine and others).

## wp-config.php overrides (rarely needed)

```php
define( 'RC_ROCKET_LICENSE_SERVER', 'https://other.example' ); // another license server
define( 'RC_ROCKET_UPDATE_CHANNEL', 'beta' );                 // overrides the setting
define( 'RC_ROCKET_UPDATE_GITHUB', '' );                      // updates off
```

An old `RC_ROCKET_UPDATE_GITHUB` line naming this repository is ignored.
