# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Stack

Plain PHP + MySQL + Apache (XAMPP), server-rendered HTML, one global `assets/css/style.css` and modular vanilla JS in `assets/js/`. No framework, no build step, no node_modules in the app.

## Users

- **Players**: casual futsal/football players who want to find a free court near them and book a slot in under a minute, without phone calls.
- **Managers**: owners/operators of one or more courts who need to keep calendars full, track bookings, availability, and payments.
- **Admin**: the platform operator overseeing managers, bookings, settlements, users, and legal/content pages.

## Product Purpose

GoalSpace connects players to nearby futsal courts. Players search by location/date, see live availability, and book a slot instantly with a small advance payment (partial or full, cash or digital). Managers keep their courts visible and manage their calendar and money. The whole user journey is three steps: find a court, pick a slot, show up and play.

## Positioning

Live availability that actually reflects each day's bookings, per-court, per-slot - not just a listing directory. A player can see how many slots are left right now and grab one in under a minute, and managers keep their calendar full with instant confirmation instead of phone tag.

## Operating Context

- Player: home → search (location/date) → ground page (gallery, reviews, slots) → booking form → payment online (partial) or pay at court → confirmation receipt → my bookings → details/reschedule.
- Manager: dashboard (stats) → ground management → booking list (approve, mark paid, cancel) → promos → reviews, availability, billing/status.
- Admin: dashboard → users → grounds → bookings → settlements → pages/site editor → contact messages.
- Cash on-court is a first-class path: "pay at court / settle on arrival" is a supported flow.

## Capabilities and Constraints

- Real-time per-slot availability derived from the bookings table; bookings can be counted, filtered by date.
- Three payment states: paid, partial (advance), unpaid/pending - with a dedicated `pages/payment.php` flow.
- Booking refund policy: ≥24h free full refund, <24h 50% fee, after start no refund.
- Email-less verification built around OTP codes (`sendOTP` helpers in `includes/functions.php`).
- Distinct roles with permission guards: player, manager, admin; `role manager/admin` sees manager tooling (kept guarded server-side).
- Content pages editable by admin via a `pages` table (legal pages and custom page content live in the database).
- Server-rendered; all navigation is traditional (no SPA). Every user-facing action has a server page.
- No build step, no CI tier. Assets are committed raw. Front-end motion must degrade safely with `prefers-reduced-motion` and never hide content.

## Brand Commitments

- Name. Untitled - if Project Name in copy, "Readiness to book".
- Sports brand theme: deep green-charcoal surfaces with emerald + lime accents. (Body is page-grey/white; emerald is the action color; lime only as a rare glow such as avatar initials.)
- Tone in copy is direct, friendly, no calls needed ("No calls needed" is on the hero).
- UI identifies: parking place "courts", not "grounds" (but DB table `grounds`); a slot is 1 hour.

## Evidence on Hand

- Real copy/labels in every page (search, booking, payment, receipts, notifications).
- No CMS content yet pending: empty states already designed (empty dashboard, calls "No grounds yet", etc.).
- No product images or logos; ground covers are uploaded by managers. Landing hero uses a CSS `pitch` texture, not a photo.

## Product Principles

- **Book in under a minute**: reduce steps, show free slots, confirm instantly. Every click friction costs a player.
- **Honest availability**: if a slot is gone, show it gone; never over-sell.
- **Manager calm**: the manager sees what they've been paid, what's upcoming, and can act without hunting.
- **Cash-friendly**: accept a pay-book-at-court path, not just online.
- **Simple, not clever**: plain server-rendered pages, few choices per view, real language.

## Accessibility & Inclusion

- No formal standard committed beyond reasonable tag/ARIA and keyboard focus (`:focus-visible` ring defined) and `prefers-reduced-motion` handling. See DESIGN.md for the visual tokens; site is light-mode only.