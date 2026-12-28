# DNS Cluster Connector for CWP

Copies the DNS zones on a CWP (Control Web Panel) server to a WebHosting DNS Cluster. Adds a page to the CWP admin panel. On a server that runs the other panel, use the [cPanel plugin](https://github.com/Bluelavaweb/CWP-Webhosting-dns-cluster-cPanel-plugin).

**Latest version: 1.2.1.** See the [changelog](CHANGELOG.md).

## Install or upgrade

Run as root. Upgrading keeps your settings.

```bash
cd /usr/local/src
git clone https://github.com/Bluelavaweb/CWP-Webhosting-dns-cluster-plugin.git    # first time
cd CWP-Webhosting-dns-cluster-plugin
git pull                                                   # upgrades
tar xzf cwp_dnscluster.tar.gz
cd cwp_dnscluster
bash install.sh            # preview, changes nothing
bash install.sh --apply
```

Press Ctrl+F5 in CWP admin and open **DNS Cluster Connector**. The [full instructions](src/README.md) cover setup, limits, troubleshooting and removal.

## Versions

`cwp_dnscluster.tar.gz` is always the latest version. Every version is kept in [releases](releases), with checksums in `SHA256SUMS`.

| Version | Date | Change | Status | File |
|---|---|---|---|---|
| 1.2.1 | 2026-12-27 | Changed record types | **Latest** | [Download](releases/cwp_dnscluster-1.2.1.tar.gz) |
| 1.2.0 | 2026-12-27 | Changed record types | Do not use | [Download](releases/cwp_dnscluster-1.2.0.tar.gz) |
| 1.1.0 | 2026-12-27 | Instant updates | Older | [Download](releases/cwp_dnscluster-1.1.0.tar.gz) |
| 1.0.0 | 2026-12-27 | First version | Older | [Download](releases/cwp_dnscluster-1.0.0.tar.gz) |

To go back to an older version, for example 1.0.0, unpack its file and run its installer:

```bash
tar xzf releases/cwp_dnscluster-1.0.0.tar.gz
cd cwp_dnscluster
bash install.sh --apply
```

Version 1.0.0 has no hooks. If you installed them, click **Remove hooks** in the plugin before you go back to it.

## In this repository

| Path | Contents |
|---|---|
| `cwp_dnscluster.tar.gz` | The latest version, ready to install |
| `src/` | Its source code |
| `releases/` | Every version |

Never commit your cluster token or the plugin's `config.json`. This repository is public.
