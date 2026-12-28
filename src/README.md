# DNS Cluster Connector for CWP

Copies the DNS zones on a CWP server to a [WebHosting DNS Cluster](https://docs.control-webpanel.com/docs/webhosting-dns-cluster/overview).
It adds a page to the CWP admin panel and checks for new and changed zones every minute.

## Before you start

- A running WebHosting DNS Cluster with its web console on port 8899.
- An ingress source for this server. On the cluster, open **Admin > Ingress Sources > New Source**, choose type **CWP**, and copy the token.
- Outgoing TCP 8899 allowed from this server to the cluster.
- BIND running on this CWP server.

## Install

Run as root on the CWP server:

```bash
tar xzf cwp_dnscluster.tar.gz
cd cwp_dnscluster
bash install.sh            # shows what it will do
bash install.sh --apply    # installs
```

Press Ctrl+F5 in CWP admin and open **DNS Cluster Connector**.
If the menu entry is missing, open `index.php?module=cwp_dnscluster` directly.

## Set up

1. Enter the cluster URL, such as `https://dns.example.com:8899`, and the token. Leave automatic sync off and save.
2. Click **Check connection**. This tests the network and certificate, not the token.
3. Click **Push now** on one unimportant zone, then compare its records on the cluster.
4. Delete a test record from that zone, push again, and check that it disappears from the cluster.
5. Turn on automatic sync and save.

**Cluster name servers** replaces the NS records in the copy sent to the cluster. The zone on this server is not changed.

### Self-signed certificate

A real certificate is best. For a self-signed one, copy the certificate file from the cluster to this server over a
connection you trust, for example `scp`, save it as `/etc/cwp_dnscluster/ca.pem`, and enter that path. The certificate must
contain the host name used in the URL. Certificate checks cannot be turned off, because that would expose the token.

### Instant updates (optional)

Open the **Instant updates** tab and click **Install hooks**. CWP then starts a sync a few seconds after an account, domain,
subdomain or zone changes. The check every minute stays on and catches what hooks miss, such as files edited by hand.

- Hooks do nothing while automatic sync is off.
- CWP allows one file per hook. If another script already uses one, it is left alone and shown as "Used by another script".
- Upgrading the plugin refreshes installed hooks. Uninstalling removes them.
- **Last triggered** shows which hooks CWP really runs on your server. CWP also logs hook runs in `/var/log/cwp/custom_hooks.log`.

## Upgrade

Unpack the new archive and run `bash install.sh --apply` again. Settings and the token are kept.

## Limits

- **Deleted zones:** the vendor documents no delete call. The page lists zones that are gone from this server so you can delete them on the cluster.
- **Changed record types:** the cluster refuses a whole zone when a name changes between CNAME and another type, which is common after an account moves from another server. The connector then sends the same answer in the type the cluster already has, for example the addresses that `ftp` points to instead of a CNAME. The log says `NOTE`. When there is no equal form, it sends everything else and names the record to delete on the cluster.
- **Leftover records after a move:** the cluster seems to remove a record only when the server that sent it stops sending it. Records that only the old server had can stay, so compare the zone on the cluster after a move.
- **Two servers with the same zone:** the cluster takes pushes from both, and the last one wins. After you move an account, add the domain to **Zones to skip** on the old server.
- **Serial updates on the cluster:** keep them on. With updates off, a secondary name server misses changes.
- **API format:** the vendor documents two formats, `/api/ingress/zones` (zone file) and `/ingress/zone` (record list). The connector tries the first, then the second. You can fix one in the settings.
  In the record list format, `ttl` is sent as an extra field that the vendor does not document.
- **One way:** edits made on the cluster are not copied back and may be overwritten.

## Files

| Path | Contents |
|---|---|
| `/etc/cwp_dnscluster/config.json` | Settings and token, readable by root only |
| `/var/lib/cwp_dnscluster/` | Sync state |
| `/var/log/cwp_dnscluster.log` | Log |
| `/etc/cron.d/cwp_dnscluster` | Sync every minute, daily menu repair |
| `/usr/local/cwpsrv/htdocs/resources/admin/hooks/` | Optional hooks in `dns/` and `account/` |

The installer also adds one line to `/root/.cwp_autoupdate.sh`, which restores the menu entry after CWP updates.

Run by hand: `/usr/local/cwp/php71/bin/php /usr/local/lib/cwp_dnscluster/engine.php push example.com`

## Remove

```bash
bash uninstall.sh --apply            # keeps settings
bash uninstall.sh --apply --purge    # deletes settings and log too
```

Install scripts are adapted from [cwp-forge](https://github.com/riyajkm/cwp-forge) (MIT, see `LICENSE-cwp-forge.txt`).
