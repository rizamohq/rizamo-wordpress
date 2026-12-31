# Rizamo for WordPress

Auto post your WordPress posts and WooCommerce products to Instagram, Facebook, TikTok, Threads, LinkedIn, YouTube, Google Business Profile, X, Bluesky, Telegram and Discord with [Rizamo](https://rizamo.com), with a caption for each network.

Free for 2 social accounts, with unlimited posts, profiles, seats and agents, and the API and MCP included. No card.

- The plugin is in [`rizamo/`](rizamo/), with its WordPress.org readme in [`rizamo/readme.txt`](rizamo/readme.txt).
- Install: search for Rizamo under Plugins, Add New ([wordpress.org/plugins/rizamo](https://wordpress.org/plugins/rizamo/)), then add a Rizamo API key under Settings, Rizamo.
- Release: raise `Version` and `RIZAMO_VERSION` in `rizamo/rizamo.php` and `Stable tag` in `rizamo/readme.txt`, merge, then push a tag with that version (such as `1.1.0`). The Release workflow publishes it to WordPress.org with the banner, icon and screenshots in [`.wordpress-org/`](.wordpress-org/).
- Docs: [docs.rizamo.com](https://docs.rizamo.com). Issues and ideas: GitHub issues on this repository.

- Tests: `php tests/settings-sanitize.php`, `php tests/google.php`, `php tests/captions.php` and `node tests/captions.mjs`. `tests/caption-lengths.json` holds what Rizamo's API counts for each text: the plugin's PHP and the editor's script must both agree with it.

GPL-2.0-or-later.
