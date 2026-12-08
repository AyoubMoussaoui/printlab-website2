<?php
/* Template for the mailbox login. NOT used as it is.

   Copy it to the "printlab-data" folder (next to the web folder, outside the
   public area; see inc/reviews.php) under the name mail-config.php and fill in
   the real values there. That file is never put into the repository and a
   deployment does not touch it.

   host:   outgoing mail server of the info@ mailbox (as in Outlook)
   port:   465 with 'ssl', or 587 with 'tls' (STARTTLS)
   user:   the mailbox login, usually the full address
   pass:   the mailbox password

   Optional (monitoring, see README):
   alert_to:  address that gets a mail when the daily self-test fails
   imap_host / imap_port: mailbox server for the self-test (default: host, 993)
*/
return [
    'host'   => 'mail.example.com',
    'port'   => 465,
    'secure' => 'ssl',
    'user'   => 'info@printlab-trier.de',
    'pass'   => 'CHANGE-ME',
    // 'alert_to' => 'you@example.com',
];
