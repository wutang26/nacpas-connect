# NACPASI MikroTik RouterOS Agent

Target: RouterOS 7 / hEX S E60iUGS.

## Current implementation

The bootstrap defines `nacpasiRun`. Importing the file defines the function only:
it does not install a scheduler and does not alter WAN, LAN, DHCP, NAT, firewall,
bridge, HotSpot server, or interface configuration.

Each manual run:
1. Sends an HTTPS heartbeat.
2. Polls Laravel for at most one command.
3. Executes a supported command.
4. Sends an ACK using the command UUID and claim token.

Supported command types:
- `verify_portal_client`
- `provision_hotspot_user`
- `authorize_client`
- `disconnect_client`

## RouterOS behavior

- Provisioning refuses to modify the existing HotSpot server profile if MAC
  authentication is not already enabled.
- Per-session profiles use upload/download rate-limit ordering.
- HotSpot users are bound to the exact MAC and use `shared-users=1`.
- Authorization uses `/ip hotspot active login` and verifies the active entry.
- Disconnect removes the matching active entry and the NACPASI-owned user,
  then verifies both are absent.
- Laravel remains authoritative for the absolute expiry and queues disconnect.
  RouterOS receives a remaining lifetime as a secondary session timeout.

## Configure securely

1. Confirm RouterOS version and router clock.
2. Confirm the router trusts the CA chain for `nacpasi.co.tz`.
3. Register the MikroTik integration and router API token in NACPASI.
4. Import this file only after reviewing it.
5. Set the global `nacpasiToken` in the RouterOS terminal using the secure
   administration process; never commit the token.
6. Run `nacpasiRun` manually and inspect the log and Laravel command status.

Do not disable certificate verification to work around TLS errors.

## Important validation limitation

This script has not yet been executed on the target hEX S. RouterOS scripting
syntax, HotSpot MAC-authentication behavior, and command responses must be
validated against the actual RouterOS 7.24.8 device before production use.

Do not install a scheduler or begin customer phone/payment testing until:
- the script imports without errors on a test RouterOS environment;
- all four command types are verified on the router;
- disconnect is confirmed to remove actual Internet access;
- Laravel ACK proofs and automated tests pass.
