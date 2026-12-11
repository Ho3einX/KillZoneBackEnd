# Unresolved business decisions (need Owner confirmation)

The specification left the rules below open, or only gave them as examples. Each one is implemented with a **safe default** so the platform can run today. Almost all of them are runtime settings the Owner can change without a code change (`PUT /api/v1/owner/settings/{group}`; sensitive groups need the Owner password). Every default value below was checked against `app/Config/defaults.php` and the code that enforces it.

Notation: money is integer Toman, and percentages are basis points (bps), where `1000 bps = 10%`.

Please confirm or change each item. **Items marked ⚠ affect money.**

| # | Decision | Current safe default | Where it lives | Alternatives / notes |
|---|---|---|---|---|
| 1 ⚠ | Platform fee on paid entry fees | **10%** (`default_platform_fee_bps = 1000`). A room may override it within **0–30%** (`min_platform_fee_bps = 0`, `max_platform_fee_bps = 3000`). Free rooms are always 0%. | `fees.*`; enforced in `RoomService` and `SettingsValidator` (min ≤ default ≤ max) | Different default; narrower or wider override range; fee charged on prizes instead of entries |
| 2 ⚠ | Leftover money after a settlement (unassigned prize share, rounding remainder from `floor()` division) | Goes to the **platform** (`remainder_policy = platform`) | Per-room `payout_config.remainder_policy`; default in `PayoutConfigValidator` and `SettlementService` | `undistributed` (stays in the room pool for manual handling) is already supported per room; rolling it over to the next room is not implemented |
| 3 ⚠ | Correcting a published result after the winner already **spent** the prize | **Correction is blocked** with `409 correction_insufficient_funds` (`results.correction_insufficient`). No wallet is ever driven negative. | `SettlementService` (reversal journal) | Allow negative balances (debt) that are recovered from future winnings or deposits; or let the platform absorb the loss |
| 4 ⚠ | Refund when staff **cancel** a room | **100%** of the entry fee, with proportional platform-fee reversal (`cancel_refund_bps = 10000`) | `rooms.default_refund_policy`; overridable per room | Partial refund; keep the platform fee |
| 5 ⚠ | Refund when a player **leaves before the registration deadline** | Leaving is **allowed**, with a **100%** refund (`leave_allowed = true`, `leave_refund_bps = 10000`) | `rooms.default_refund_policy`; overridable per room | Lower refund, or no leaving after N minutes before start |
| 6 ⚠ | Refund for **losing** players in prize rooms | **0%** (`loser_refund_bps = 0`) | Per-room `payout_config` (team_placement); default in `PayoutConfigValidator` / `SettlementCalculator` | A consolation percentage of each loser's own fee (0–10000 bps is already supported per room) |
| 7 ⚠ | **Absent** players (marked manually by staff) | **Excluded** from both prize shares and loser refunds (`include_absent_in_prize = false`, `include_absent_in_loser_refund = false`) | Per-room `payout_config` | Include them; refund absent players' fees |
| 8 ⚠ | Withdrawal destination | **Any card** the user enters (`destination_policy = any_card`). The registered card is used when none is given. | `wallet.destination_policy` | `registered_card_only` (safer against account takeover; already supported) |
| 9 ⚠ | Maximum single withdrawal | **50,000,000** Toman (`max_withdraw_amount`). The spec's fixed rules also apply: available balance ≥ 5,000, and amount strictly > 20,000. | `wallet.*`; enforced in `WithdrawalService` | Daily/monthly caps per user (not implemented) |
| 10 ⚠ | Deposit limits | Amount **10,000 – 100,000,000** per request. At most **3 pending** requests per user. | `deposits.min_amount`, `deposits.max_amount`, `deposits.max_pending_per_user`; enforced in `DepositService` | Different limits; daily total cap |
| 11 ⚠ | Changing the registered bank card | Needs **staff review** (`card_change_requires_review = true`). The first registration needs only the user's explicit confirmation. There is no automatic bank verification. | `wallet.card_change_requires_review`; `CardService` | Immediate change with a cooling-off period on withdrawals |
| 12 | Room capacity limits | **Battle Royale 2–100**, **Multiplayer 2–20** players (capacity must also be a multiple of the slot size: solo 1, duo 2, squad 4) | `rooms.capacity_limits`; `RoomService` | Other bounds per game type |
| 13 ⚠ | Team registration: the leader's own invitation | The **leader is auto-accepted**, and their entry fee is charged at request time (`leader_auto_accept = true`). Other members accept and pay individually. | `rooms.leader_auto_accept`; `RoomInvitationService` | Leader must accept like everyone else |
| 14 | Leaving a team after its matches are over | **Immediate** (`post_match_leave_policy = immediate`). Leaving during active room participation is always blocked. | `teams.post_match_leave_policy`; `TeamService` | `leader_approval` (already supported) |
| 15 | Active teams per user | At most **1** (confirmed by the Owner). Deleting the team, or leaving it, frees the slot immediately. | `teams.max_active_teams_per_user`; `TeamService` | Another limit |
| 16 | Meaning of "Win Rate" | The UI's "Win Rate" is the **admin-assigned score**. A result changes it only by the `score_delta` staff enter (or a manual adjustment). It is never computed from wins, kills, assists or match counts. | `ScoreService`, `ResultService` | A computed win percentage (would need a definition of a "win" per game type) |
| 17 ⚠ | Kill-based payouts whose per-kill total exceeds the room budget | **Settlement is blocked** (`cap_rule = block`, `422 budget_exceeded`) until staff fix the result or the room's rule | Per-room `payout_config.cap_rule`; default in `PayoutConfigValidator` / `SettlementCalculator` | `proportional` scale-down (already supported per room); platform tops up |
| 18 | Rank tiers | The seeded tiers are **examples only**: جام چوبی 0–100, برنز 100–400, نقره 400–800, طلا 800–1400, افسانه 1400+, each with a top-30 leaderboard | `database/seeds/002_rankings_seasons.php`; editable via `PUT /api/v1/owner/rank-tiers` | The Owner's real tier names and boundaries |
| 19 | Season length and rollover | **30-day** seasons with **automatic rollover** by cron (`length_days = 30`, `auto_rollover = true`). Scores become `floor(score / 2)` (fixed by the spec). | `seasons.*`; `SeasonService` | Calendar-month seasons; manual rollover only |
| 20 | Admin passwords | Admins **may change their own password** (`allow_self_password_change = true`). There is **no password recovery** by email or OTP; the Owner issues temporary passwords. | `admin_security.allow_self_password_change`; `AdminAuthService` | Forbid self-change (Owner-managed only) |
| 21 | Data retention | Operational logs **30 days**, idempotency keys **30 days**, rate-limit counters 48 hours. The audit log, ledger, security events and score history are **never** pruned. | `retention.*`; `CronRunner::cleanup` | Longer retention for legal/tax reasons |
| 22 | Uploads | Max **5 MB** per image (`max_kb = 5120`), at most 4096×4096 px, **60 uploads per user per day** (`daily_quota = 60`). Signed private-file links last **300 s**. | `uploads.*`; `FileService` | Other limits |
| 23 | Gmail address normalisation | Addresses are only trimmed and lower-cased. Gmail dots and `+tags` are **not** stripped, so `a.b@gmail.com` and `ab@gmail.com` are two accounts. | `App\Support\EmailRules` | Canonicalise (stops multi-accounting with one mailbox, but must be decided before launch because existing rows would collide) |

## How to change a default

```http
PUT /api/v1/owner/settings/fees
Authorization: Bearer <owner access token>
Content-Type: application/json

{"values": {"default_platform_fee_bps": 1200}, "confirm_password": "<owner password>"}
```

Per-room rules (items 2, 4–7, 17) are set in each room's `refund_policy` / `payout_config` when it is created. They are locked after the first registration, so changing a default affects only **new** rooms.
