# DESIGN.md - GoalSpace visual world

Mobile-first, server-rendered, light-only product UI. The surface mode is **Operate** for dashboards/booking and **Persuade** for the landing hero - but the same evergreen sports brand system runs across both.

## Design Read

"Reading this as: local-sport booking product (players + court managers + admin) with a calm, premium-emerald world - closer to Linear-style restraint than to a party template; density tuned so a venue booker lands on the next action in one glance."

- DESIGN_VARIANCE: 5 (offset but predictable, Operate surfaces straight)
- MOTION_INTENSITY: 3 (feedback + one hero moment only)
- VISUAL_DENSITY: 4 (daily-app spacing, comfortable scan)

## Tokens

See `assets/css/style.css` `:root` (authoritative). Highlights:

- **Brand** (action): `--brand #059669` (emerald-600), darken on hover `--brand-700 #065f46`, soft halo `--brand-soft #dcfce7`. Rare flash: `--lime #34d399`.
- **Surfaces**: `--page #f7f9f6` (canvas), `--bg #ffffff` (cards), `--bg-soft #eff2ee`, `--bg-tint`.
- **Ink**: `--ink #101814` (headings/body), `--ink-2 #425349` (secondary), `--ink-3 #6e8175` (muted/meta). Tinted green-grey on purpose - never pure grey.
- **Lines**: `--line #e1e5e1`, `--line-2`.
- **Semantic**: ok=`#10b981`, warn=`#b45309`, danger=`#ef4444`, each with a soft + `*-soft` pair.
- **Shape**: radius `--r-lg 12 / --r-md 8 / --r-sm 6`; shadows `--s1..s3` Cal.com scale; ring `--ring` for focus.
- **Type**: `--font 'Inter', system-ui…`; h1 32 / h2 24 / h3 16 / h4 14, weight 800/700, tracking -0.02em, line-height 1.16 headings, body 15/1.7.

## Rules

- **Cards are the unit, kept light.** Booking/ground cards carry only identity (name, date/time, price) - status chips and the full payment story live on the details page. Nothing rests in a nested card.
- **Emerald is the action color.** It means "press me" (buttons, primary links, the focus ring). Lime is only the rare glow (avatar ring). On nudge blacks keep things lugubriously quiet.
- **Flat + 1px line, not heavy borders.** Use a border, not a thick colored left-rail, for cards. Segue sections with white space rather than tinted panels where possible.
- **Mood**: light canvas, calm emerald, and a flat content plane. Error/warn are only semantic.
- **Semantic color is allowed inside content surfaces** (paid/part/pending badges), tinted from the role hue.
- **Two-zone booking card**: date + identity on the left; price/status/action on the right. `booking_card`/`booking_card_mini` in `includes/functions.php` own this.
- **Motion is presentational only.** `.btn` presses scale 0.98, reveals rise 0.6s ease-out, no keyframes that fight `prefers-reduced-motion`. Never animate `layout` or the full card stack.

## Voice

Action labels name the action ("Pay now", "Details", "Start the booking"). Error copy names the problem and the fix; success copy confirms. No honesty-restating subheads in the muted helper position. `class="muted"` is reserved for genuinely ancillary stops (some picked parks, "(optional)").

## Anti-patterns to avoid

- Purple-to-blue gradients (`--lila` default). We run emerald.
- Grey-on-color secondary text that fails 4.5:1 on the tint.
- Center hero + three-card grid for marketing - our landing is hero-pitched + search.
- Card-with-card nesting and hard offset boxes.
- Inter usage is fine here as the project-neutral OS font (operate mode), with 1.15 heading radius.