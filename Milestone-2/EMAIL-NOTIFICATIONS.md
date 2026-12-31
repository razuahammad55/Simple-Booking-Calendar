# Booking emails

When a guest submits a booking request, Bluebird Booking sends a new-request
alert to the administrator and an acknowledgement to the guest, provided the
respective notification switches are enabled. The request remains pending. The
owner contacts the guest directly, collects payment manually, and then approves
the booking in WordPress. The guest request describes the owner reaching out and
the guest paying directly via CashApp or Venmo. The booking form does not collect
payment; the plugin does not track or verify payment or enforce deadlines.

When the owner approves or declines the request in WordPress, the guest receives
the corresponding update immediately if status notifications are turned on.
Approval confirms the stay; collecting payment before approval is handled by the
owner, not enforced by the plugin. The existing cancellation email also uses the
status notification switch.

The administrator email includes the guest's contact details and notes. Its
**Review in WordPress** button opens the bookings list filtered to that booking
reference; the owner must sign in with permission to manage bookings. The
personalized **Email** button opens a message addressed to the guest. A
declined request includes a link to the site's Suites archive.

Configure the administrator address, sender name/address, business name,
brand accent, date format, currency symbol and notification switches in the
plugin settings. Guest emails set Reply-To to the configured administrator
address, falling back to the WordPress administrator address when necessary.
If neither is a valid address, the footer directs the guest to the website
instead. Make sure the administrator address is a monitored inbox, even if the
configured sender is a no-reply address. WordPress mail delivery still depends
on the site's mail/SMTP configuration; the plugin cannot guarantee delivery.

The email cards are up to 800 pixels wide on desktop and adapt to smaller
screens. Their decorative PNG icons are normally included as inline MIME parts,
so compatible mail apps can show them without fetching external images. Mail
integrations that bypass WordPress's PHPMailer hook instead use image URLs
under the plugin's `public/images/email/` directory, which should remain
publicly accessible. Some email apps can hide images; text and buttons remain
usable with images turned off.

A booking does **not** save a price or a payment status. The request and approval
emails calculate the rate and total from the suite's current nightly rate and
currency when each email is sent. The approval email displays **Paid in full**
because the owner is expected to collect payment before approving; the plugin
does not verify payment. A rate or currency changed after the request can change
the amount shown in the approval email, so check that the current rate matches
the amount agreed with the guest. If no valid rate is available, the approval
email omits the amount rather than showing zero. Decline and cancellation emails
do not show an amount; the decline email says only that the booking form itself
did not collect payment.

Guest request and approval emails show check-in and check-out instructions from
**Settings → Booking rules**. They default to **3:00 PM** and **11:00 AM**,
respectively, including on existing installations. Verify these local property
times before sending emails. Change either time in settings, or leave it blank
to omit that instruction. These are current site-wide settings, not per-booking
or per-suite times, and are displayed as local wall-clock times without timezone
conversion.
