# Changelog

Versions are numbered MAJOR.MINOR.PATCH: a fix raises the last number, a new feature the middle one, and a change that breaks existing setups the first one.

## 1.2.1 (2026-12-27)

- When a name has another record type on the cluster, the same address is sent in the type the cluster already has.
- Clearer message when a record has to be deleted on the cluster by hand.
- Tested on a simulated cluster. Not yet confirmed on a real one.

## 1.2.0 (2026-12-27)

**Do not use this version.** Its fix for changed record types did not work on a real cluster. Use the latest version.

- First attempt at handling a name that changes between CNAME and another record type.

## 1.1.0 (2026-12-27)

- New **Instant updates** tab that installs, repairs and removes CWP hooks.
- Works with the PHP 7.2 that some CWP versions include.

## 1.0.0 (2026-12-27)

- Copies DNS zones from CWP to a WebHosting DNS Cluster.
- Admin page with settings, zone status and push buttons.
- Checks for changes every minute.
