# Tunet for Mestring

Astro site with a membership form and a small member list in PHP. Page content is in
`src/pages/index.astro`; replace the text in [brackets].

- `npm run dev`: the page only, at http://localhost:4321 (the form needs PHP)
- `npm run build`: builds everything to `dist/`
- `php -S localhost:8000 -t dist`: the built site with form and `/admin/`
- `php test.php`: tests sign-up and `/admin/` with a temporary database
- Pushing to `main` builds the site and uploads `dist/` to `public_html/default/` at Domeneshop. It needs the
  repository secrets `SFTP_USER` and `SFTP_PASSWORD`. Files removed from the project
  must be deleted from `public_html/default/` by hand.

## Members

- `public/medlem.php` receives the form, `public/admin/` is the member list.
- Copy `config.example.php` to `private/config.php`, both here and on the server, where `private/` is
  next to `public_html/`.
- `php public/admin/setup.php person@example.no` creates the tables and an administrator, and prints
  the password. Run it again for the same person to give them a new password.
- `setup.php` does not change existing tables. A database from before the address field needs this once,
  before the new version is published:
  `ALTER TABLE members ADD address VARCHAR(200) NOT NULL DEFAULT '';`
- The fee is written in the "Bli medlem" section of `src/pages/index.astro`.
- `vippsNumber` and `vippsLink` are set at the top of the same file. "Vipps nå" does nothing until
  `vippsLink` is filled in with the payment link from portal.vippsmobilepay.com.

## Before the form opens

- Test against their MySQL database; so far only SQLite has been tested.
- Check that `REMOTE_ADDR` is the visitor's address. If it is a proxy, everyone shares one limit for
  sign-ups and login attempts.
- Turn on forced https and set up the nightly backup.
- Publish the privacy statement.
