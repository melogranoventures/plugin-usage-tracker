# Changelog

## 1.6.0

- A host can put the cron hook under its own prefix: pass it as the third argument of the collector (`<prefix>_usage_tracker_send`). An event scheduled under the library's name is moved at the time it was due and then unscheduled. Without a prefix the hook is unchanged.
- Amelia Stay: the collector reads only what the free plugin stores. Licence data and the use of add-on features (Stripe, PayPal, calendar connections, coupons, invoices) come from the add-on through the `ameliastay_usage_add_on_data` filter; without an answer they are left out, `license` is `free` and `license_activated` is `false`. Payload keys and types are unchanged. No payment access token is read.
- Nothing outside `src/Collectors/Plugin/` refers to a product's collector, so a host can ship the package with its own collector only.
- New optional interfaces: `ReplacesCronHooksInterface`, `StoresUsageDataInterface`.
