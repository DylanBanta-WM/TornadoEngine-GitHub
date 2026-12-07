# Tornado Engine GitHub

A [Tornado Engine](https://github.com/DylanBanta-WM/TornadoEngineCore) module: connect a GitHub account, and publish modules made in `web/modules` (for example by Chat) as:

- **Private**: on GitHub only.
- **Public**: on GitHub, with the topic `tornado-engine-module`.
- **Public with Packagist**: also on Packagist, so other districts can install it from their Modules page.

Add your GitHub OAuth app Client ID and the district's Packagist username and API token in Administration → GitHub. Connect a shared district GitHub account there, or let each person connect their own on their Profile (Access 0.12+). Publish from a local module's Publish button on /modules, or ask Chat.

With Core 0.41+, changes a site made to Core or an official module it can't push to can be suggested instead of released: a pull request from a copy (fork) on the person's GitHub account (Settings → Updates → Your changes, or ask Chat).
