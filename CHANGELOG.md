# Changelog

All notable changes to Hypegate are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-05

### Added
- Themed confirmation modals before emptying the cart, removing a cart item, and before admin reservation cancellation and customer disable / enable ([#40]).
- Branded HTML and plain-text emails for email confirmation and password reset, with a shared layout, button, fallback link and footer ([#41]).
- Clicking the email confirmation link now confirms the address **and signs the user in**, even from a new browser. Disabled accounts are confirmed but not signed in; a second click goes to the login page ([#41]).
- Themed error pages for 403, 404, 500 and other errors; the 500 page works without the database ([#39]).
- Sign-up rate limit: 5 new accounts per hour per IP address (sliding window, HTTP 429 over the limit) ([#43]).
- Accessibility: `aria-current="page"` on the active "My tickets" link, accessible names on the Tour button and the icon-only Copy buttons ([#43]).
- Test coverage for profile, registration, password reset, disabled accounts, every admin page and action, and ticket stock handling ([#42]); the suite grows from 115 to 241 tests.
- README sections for demo accounts, Mailpit, rate limits and screenshots; this CHANGELOG; an MIT `LICENSE` (docs PR).

### Changed
- Reset-password pages use the same card layout as login and sign-up, with the show-password toggle ([#39]).
- Change-password page matches the profile card design ([#38]).
- The event page quantity stepper uses the shared stepper style of the cart ([#40]).
- Sign-up success message explains that the email link signs you in ([#41]).

### Fixed
- The email confirmation link was always rejected as invalid: the button URL was HTML-escaped twice (`&amp;amp;`), which broke the signed query string ([#41]).
- Flash messages of type `verify_email_error` and `reset_password_error` (and any other unknown type) now get the right colour ([#39]).
- No success message after sign-up ([#39]).
- Saving an event in the admin without uploading a new poster gave a 500 when the old poster file was missing on disk ([#43]).
- Saving a new or existing event, venue or ticket type with an empty start date, end date, price, capacity or quantity gave a 500 instead of a form error ([#44], [#45]).
- Admin confirmation modals did not open: a CSS import in `assets/admin.js` became a `data:` URL module that the CSP blocked, so the whole admin script never ran ([#46]).

### Removed
- Unused Stimulus demo controller `hello_controller.js`, unused `_logout_form.html.twig` (it had inline styles) and duplicate CSS rules ([#43]).

## [1.0.1] - 2026-12-01

### Fixed
- Cart quantity updates now respect the remaining stock; the cart gets a quantity stepper and a themed modal instead of the browser's native confirm dialog ([#36]).

## [1.0.0] - 2026-12-01

First release ([#35]).

### Added
- Event catalogue with search, category, city, date, price and availability filters, and pagination ([#8], [#9], [#24]).
- Event detail pages with ticket types and live stock ([#20], [#22]).
- Session cart and reservation checkout with stock checks ([#10], [#11]), customer cancellation ([#15]) and QR code tickets ([#16]).
- Registration with email confirmation and resend ([#1], [#5], [#6]), password reset ([#3]), profile ([#2]) and CSRF-protected logout ([#19]).
- EasyAdmin back-office: categories and venues ([#4], [#7], [#14]), events ([#21]), reservations ([#18]), customers with enable / disable ([#23]), and dashboard statistics ([#27]).
- Security hardening: enforced nonce-based CSP and security headers ([#28], [#29], [#31]).
- Bootstrap 5 storefront UI, account pages, theme switch, guided tour and animations ([#25], [#26], [#30], [#32]).
- Rich fake demo data ([#34]), README and CODEOWNERS ([#33]).
- GitHub Actions CI with MySQL ([#12]) and functional tests ([#17]).

[Unreleased]: https://github.com/Rami-Boubakri/Hypegate/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/Rami-Boubakri/Hypegate/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/Rami-Boubakri/Hypegate/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/Rami-Boubakri/Hypegate/releases/tag/v1.0.0
[#1]: https://github.com/Rami-Boubakri/Hypegate/pull/1
[#2]: https://github.com/Rami-Boubakri/Hypegate/pull/2
[#3]: https://github.com/Rami-Boubakri/Hypegate/pull/3
[#4]: https://github.com/Rami-Boubakri/Hypegate/pull/4
[#5]: https://github.com/Rami-Boubakri/Hypegate/pull/5
[#6]: https://github.com/Rami-Boubakri/Hypegate/pull/6
[#7]: https://github.com/Rami-Boubakri/Hypegate/pull/7
[#8]: https://github.com/Rami-Boubakri/Hypegate/pull/8
[#9]: https://github.com/Rami-Boubakri/Hypegate/pull/9
[#10]: https://github.com/Rami-Boubakri/Hypegate/pull/10
[#11]: https://github.com/Rami-Boubakri/Hypegate/pull/11
[#12]: https://github.com/Rami-Boubakri/Hypegate/pull/12
[#14]: https://github.com/Rami-Boubakri/Hypegate/pull/14
[#15]: https://github.com/Rami-Boubakri/Hypegate/pull/15
[#16]: https://github.com/Rami-Boubakri/Hypegate/pull/16
[#17]: https://github.com/Rami-Boubakri/Hypegate/pull/17
[#18]: https://github.com/Rami-Boubakri/Hypegate/pull/18
[#19]: https://github.com/Rami-Boubakri/Hypegate/pull/19
[#20]: https://github.com/Rami-Boubakri/Hypegate/pull/20
[#21]: https://github.com/Rami-Boubakri/Hypegate/pull/21
[#22]: https://github.com/Rami-Boubakri/Hypegate/pull/22
[#23]: https://github.com/Rami-Boubakri/Hypegate/pull/23
[#24]: https://github.com/Rami-Boubakri/Hypegate/pull/24
[#25]: https://github.com/Rami-Boubakri/Hypegate/pull/25
[#26]: https://github.com/Rami-Boubakri/Hypegate/pull/26
[#27]: https://github.com/Rami-Boubakri/Hypegate/pull/27
[#28]: https://github.com/Rami-Boubakri/Hypegate/pull/28
[#29]: https://github.com/Rami-Boubakri/Hypegate/pull/29
[#30]: https://github.com/Rami-Boubakri/Hypegate/pull/30
[#31]: https://github.com/Rami-Boubakri/Hypegate/pull/31
[#32]: https://github.com/Rami-Boubakri/Hypegate/pull/32
[#33]: https://github.com/Rami-Boubakri/Hypegate/pull/33
[#34]: https://github.com/Rami-Boubakri/Hypegate/pull/34
[#35]: https://github.com/Rami-Boubakri/Hypegate/pull/35
[#36]: https://github.com/Rami-Boubakri/Hypegate/pull/36
[#38]: https://github.com/Rami-Boubakri/Hypegate/pull/38
[#39]: https://github.com/Rami-Boubakri/Hypegate/pull/39
[#40]: https://github.com/Rami-Boubakri/Hypegate/pull/40
[#41]: https://github.com/Rami-Boubakri/Hypegate/pull/41
[#42]: https://github.com/Rami-Boubakri/Hypegate/pull/42
[#43]: https://github.com/Rami-Boubakri/Hypegate/pull/43
[#44]: https://github.com/Rami-Boubakri/Hypegate/pull/44
[#45]: https://github.com/Rami-Boubakri/Hypegate/pull/45
[#46]: https://github.com/Rami-Boubakri/Hypegate/pull/46
