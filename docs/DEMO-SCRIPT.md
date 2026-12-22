# Dinevara demo script (5 minutes)

Audience: a restaurant owner or a hiring reviewer. Everything below
runs on the seeded demo (`php artisan migrate:fresh --seed` +
`php artisan serve`, optionally `php artisan reverb:start`).

## 1. The guest's first impression (1 min)

Open `/r/dhaka-darbar`. Point out: Bengali-first, photography-led,
live prices from the same menu the POS uses. Switch branch to Banani —
the kacchi price changes to ৳480 and Firni shows "আজ নেই" (86 sync).
Toggle EN — the branch choice survives. Open a dish: allergen
information is honest ("Contains: egg, milk" vs "ask staff" when
unverified).

## 2. QR ordering from the table (1.5 min)

Open `/t/dhaka-darbar/1?k=demo-t1` (phone width). Add Mutton Kacchi
with "Extra egg", place the order. You land on live tracking:
"রান্নাঘরে পৌঁছেছে". Mention: the link is signed and rotatable, the
order is idempotent (double-taps can't duplicate), prices are
resolved on the server.

## 3. Kitchen display (1 min)

Log in as `kitchen@dhaka-darbar.test` / `password`, open Kitchen.
The QR ticket is there with a ticking timer. Tap the item twice
(queued → preparing → ready). Switch to Expo: the table shows
"Ready to serve"; serve all. Show the 86 button: 86 the kacchi and
watch it disappear from the QR menu and mark "আজ নেই" on the public
menu; restore it from the KDS strip.

## 4. Floor plan + bill (1 min)

Back on the guest phone: tracking now says "পরিবেশিত". Tap
"বিল চাই". Open Floor plan as owner: T1 is red "Bill requested" with
the request panel; mark it Done. Open POS, select T1, Issue invoice,
Take payment (cash), close the table. The guest's visit is complete
without ever queueing at the counter.

## 5. Owner control (30 s)

Admin → Website → Site content: edit the hero headline, Preview
(yellow banner, unpublished), Publish — the public site changes
instantly; roll back from Revisions. Admin → Products: dietary tags
and allergen verification live next to price and station.

## Talking points if asked

- Money is integer paisa; split bills reconcile to the paisa.
- Realtime is Reverb; kill it and every screen keeps polling with a
  visible badge (try stopping Reverb mid-demo).
- CI runs the full Pest suite, Larastan, a Redis-down scenario, a
  backup/restore drill and this exact browser flow on every merge.
