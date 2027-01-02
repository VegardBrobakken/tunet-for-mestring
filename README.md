# Tunet for Mestring

Astro site with a membership form and a small member list in PHP. Page content is in
`src/pages/index.astro`; replace the text in [brackets].

- `npm run dev`: the page only, at http://localhost:4321 (the form needs PHP)
- `npm run build`: builds everything to `dist/`
- `php -S localhost:8000 -t dist`: the built site with form and `/admin/`
- `php test.php`: tests sign-up, payments and `/admin/` with a temporary database and a stand-in for Vipps
- Pushing to `main` builds the site and uploads `dist/` to `public_html/default/` at Domeneshop. It needs the
  repository secrets `SFTP_USER` and `SFTP_PASSWORD`. Files removed from the project
  must be deleted from `public_html/default/` by hand.

## Members

- `public/medlem.php` receives the form, `public/admin/` is the member list.
- Bots are stopped by a hidden field, a limit per IP address, and a script that sends how long the page has been
  open. Sign-ups after less than 3 seconds (`MIN_TIME`), or without JavaScript, are refused.
- New members from the form get a membership card by email when they sign up, before they have paid. The card is
  a PDF of 89 x 51 mm, made in `public/admin/medlemskort.php`, and is sent with PHP's `mail()` from post@tunetformestring.no. Members added in
  `/admin/` get no card. If a card cannot be sent, the sign-up still works and the PHP error log says "Card not sent".
- The card's design is `public/admin/medlemskort.png`, exported from Canva without the member's details. A new design
  must be a PNG without transparency. If the white boxes move, update `CARD_BOXES` in `medlemskort.php`.
- The expiry date on the card is 31 December of the year the member signs up, because the fee is per calendar year.
- The member number is the `id` column in `members`. The database assigns it, and it never changes.
- Copy `config.example.php` to `private/config.php`, both here and on the server, where `private/` is
  next to `public_html/`.
- `php public/admin/setup.php person@example.no` creates the tables and an administrator, and prints
  the password. Run it again for the same person to give them a new password.
- `setup.php` does not change existing tables. A database from before the address field needs this once,
  before the new version is published:
  `ALTER TABLE members ADD address VARCHAR(200) NOT NULL DEFAULT '';`
- The fee is written in the "Bli medlem" section of `src/pages/index.astro` and in `src/pages/salgsvilkar.astro`.
- `vippsNumber` is set at the top of the same file.

## Vipps

- `public/medlem.php` starts the 50 kr fee (`FEE`). Vipps sends people back to `betaling.php`, which collects the money and marks the member as paid.
  The calls to Vipps are in `public/admin/vipps.php`.
- The terms of sale are in `src/pages/salgsvilkar.astro`. Each payment has a link to them, and Vipps makes people
  accept them before paying. Publish the page before the keys are added.
- Fill in the `vipps` part of `private/config.php`, see `config.example.php`. Without it, members are asked
  to pay to the Vippsnummer by hand. That is how it works until Payment Integration is approved by Vipps.
  Rename `vipps` to `vipps_off` to turn the payments off without removing the keys.
- **Never put test keys on the live server.** Going live needs keys from a production sales unit.
- If someone pays but never comes back to the site, the money is only reserved until an administrator
  opens the member list. Vipps cancels reservations after 180 days.
- "Støtt oss" does not use the API. On phones, "Vipps nå" opens the Vippsnummer in the real Vipps app, with the
  same link as its QR code; computers show only the number. See gifts in portal.vippsmobilepay.com.
- A database from before Vipps needs the payments table before the keys are added. Run
  `php public/admin/setup.php`, or this in MySQL:
  `CREATE TABLE payments (reference VARCHAR(64) PRIMARY KEY, member_id INTEGER NOT NULL, amount INTEGER NOT NULL,
  status VARCHAR(10) NOT NULL, created INTEGER NOT NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_danish_ci;`

To test on this machine, build the site, start the PHP server and pay with a test user in the Vipps MT app.
Vipps only accepts an https `site`, so it cannot send you back to localhost. Either open
`http://localhost:8000/admin/` after paying, which settles the payment, or copy `betaling.php?ref=...` from
the address Vipps sends you to and open it on `http://localhost:8000/`.

## Before the form opens

- Test against their MySQL database; so far only SQLite has been tested.
- Check that `REMOTE_ADDR` is the visitor's address. If it is a proxy, everyone shares one limit for
  sign-ups and login attempts.
- Sign up with a real address and check that the card arrives and is not marked as spam. On 2027-01-02 it
  landed in junk mail: the domain was three days old and had no DKIM record. Turn on DKIM at the web host.
- Turn on forced https and set up the nightly backup.
- Publish the privacy statement.
