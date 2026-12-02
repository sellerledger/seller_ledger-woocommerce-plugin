# Releasing to WordPress.org

The plugin directory listing at https://wordpress.org/plugins/seller-ledger/ is built from the
plugin's SVN repository, not from GitHub:

```
https://plugins.svn.wordpress.org/seller-ledger/
├── trunk/          the plugin's code: the contents of dist/seller-ledger.zip, unzipped
├── tags/0.2.0/     a copy of trunk for each released version
└── assets/         listing images: banner, icon, screenshots (never inside the plugin zip)
```

- `Stable tag:` in `readme.txt` names the folder under `tags/` that sites install and that the
  listing page reads its description, FAQ, changelog and screenshot captions from.
- `assets/screenshot-N.png` is shown with line `N.` of `== Screenshots ==` in that readme.
  `banner-772x250.png` is the header image and `icon-256x256.png` the icon.
- Changes show on the listing within a few minutes, sometimes longer.

## What you need

- `svn` (`pacman -S subversion`, `brew install subversion`).
- A WordPress.org account with commit access to the plugin, and its **SVN password**, which
  is not the login password: generate it on your WordPress.org profile under Account &
  Security. The username is case-sensitive.

## Build

1. Merge the release to `main` with `Version:` in `sellerledger-woocommerce.php`, `Stable tag:`
   in `readme.txt` and the changelog all on the new version.
2. From a clean checkout of `main`, run `./build.sh`. It builds from the last commit, so
   uncommitted changes are left out. The result is `dist/seller-ledger.zip`.

## First upload (an empty repository)

```sh
VERSION=0.2.0
svn checkout https://plugins.svn.wordpress.org/seller-ledger sl-svn
cd sl-svn

unzip -q /path/to/seller_ledger-woocommerce-plugin/dist/seller-ledger.zip -d /tmp/sl-zip
cp -R /tmp/sl-zip/seller-ledger/. trunk/
cp /path/to/seller_ledger-woocommerce-plugin/assets/*.png assets/

svn add --force trunk assets
svn propset svn:mime-type image/png assets/*.png
svn status
svn commit -m "Seller Ledger $VERSION" --username YOUR_WPORG_USERNAME

svn copy trunk "tags/$VERSION"
svn commit -m "Tag $VERSION" --username YOUR_WPORG_USERNAME
```

`svn status` should list only `A` (added) lines under `trunk/` and `assets/`. The
`svn:mime-type` property makes the images display in the browser instead of downloading.

## Later releases

```sh
VERSION=0.3.0
cd sl-svn && svn update

rm -rf /tmp/sl-zip && unzip -q /path/to/dist/seller-ledger.zip -d /tmp/sl-zip
rsync -a --delete --exclude .svn /tmp/sl-zip/seller-ledger/ trunk/
svn status | awk '/^\?/ {print $2}' | xargs -r svn add
svn status | awk '/^!/ {print $2}' | xargs -r svn rm
svn commit -m "Seller Ledger $VERSION" --username YOUR_WPORG_USERNAME

svn copy trunk "tags/$VERSION"
svn commit -m "Tag $VERSION" --username YOUR_WPORG_USERNAME
```

Never edit a folder under `tags/` after committing it; release a new version instead.

## Changing only the listing

New screenshots, banner or icon: replace the files in `assets/` and commit only `assets/`. A new
screenshot number needs a matching caption line in `readme.txt`.

Readme text (description, FAQ, captions) is read from the stable tag, so a readme-only change
goes into both `trunk/readme.txt` and `tags/<stable tag>/readme.txt` in the same commit. That is
the one edit to a tag that is allowed. Keep `readme.txt` in this repo in step.
