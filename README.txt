Dr. Marcel de Roos website
==========================

FILES
  index.html          The website
  api.php             Backend for bookings and publications (needs PHP 7.4+, any cPanel host)
  publications.json   219 publications, imported into SQLite on first run
  bookings.json       Appointment requests (starts empty)
  articles/           Full text of the 219 publications, one file each
  images/             Site photos and the 2010 newspaper scan

INSTALL
  1. Upload everything to public_html (keep the same folder structure).
  2. The database is created automatically at data/site.sqlite on the first visit, so the
     site folder must be writable by PHP (needs the pdo_sqlite extension). To back up, copy
     that file. After the first run, manage publications through Admin: editing the JSON
     files no longer changes the site.
  3. Open api.php and edit the SETTINGS at the top:
       - PASSCODE_HASH  (empty = Admin locked, unless ADMIN_PASSCODE is set on the server)
           php -r "echo password_hash('NEW-PASSCODE', PASSWORD_DEFAULT);"
       - NOTIFY_EMAIL   where new booking requests are emailed
       - FROM_EMAIL     an address on your domain (improves email delivery)
       - GCAL_ICS_URL   optional environment variable, see below
  4. Block direct access to bookings.json (it holds client details). In .htaccess:
       <Files "bookings.json">
         Require all denied
       </Files>
     (Included as .htaccess in this package.)

BOOKING
  - Visitors see free and booked 60-minute slots, Tue to Sat, 8:00 to 18:00 starts,
    at least 24 hours ahead and up to 6 weeks out. Change these in api.php and in CFG in index.html.
  - A request marks the slot as booked immediately; the client gets a confirmation email
    and Dr. de Roos gets a notification.
  - Admin link (bottom of Publications) > passcode > Bookings tab: confirm or cancel.
    Cancelling frees the slot again.

GOOGLE CALENDAR SYNC (optional)
  In Google Calendar: Settings > select the calendar > "Secret address in iCal format".
  Set that URL as the GCAL_ICS_URL environment variable. Any event in his calendar then shows as "Booked"
  on the website (refreshed every 5 minutes). Repeating events are not expanded:
  for recurring blocks, change the hours in the settings instead.

PREVIEW
  Opening index.html without PHP runs a demo: sample booked slots are shown and
  nothing is saved.
