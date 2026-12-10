# Retired VIP Builder backend (limit / F5-profile model)

These files are the **old** VIP builder backend and are **not** the live path.
`app/api/vip.php`, `app/src/vip_profiles.php` and `docs/SPEC-vipbuilder.md` were
replaced by the NetBox `ipam.Service` listener model; `vip_profiles.php` is no
longer required or loaded by anything. Kept for history only — do not re-wire.

- `vip.php` — old `app/api/vip.php`: stored a F5 "build" (limit host list,
  `virtual[]`, pools, monitors, profiles) in the `vip_build` custom field on the
  IP address and linked `vip_ssl` / `vip_address`.
- `vip_profiles.php` — old F5 object-name map (`VIP_PROFILE_*`, `VIP_LIMIT_HOSTS`).
- `SPEC-vipbuilder.md` — old spec for that limit/profile backend.
