# 20m Run Challenge — Capstone Project

**Live site:** [20mrun.com](https://20mrun.com)

A fitness challenge platform built as my software engineering capstone project for **Miller Health**, sponsored by founder John Miller. Runners, schools and community groups record 20m run results (laps completed), track their progress over time and compete on leaderboards.

The front end is built on WordPress and Elementor. The core application is a **custom WordPress plugin** of about 2,400 lines ([source](plugin/20mrun-role-plugin/20mrun_role_plugin.php)). It handles role-based access, paid sign-up, a REST API, custom database tables and three interactive dashboards.

---

## Features

### Three role-based portals

| Portal | Role | What it does |
|---|---|---|
| **Individual Runner** | `individual_runner` | Log runs, see run history and stats, check your rank on the individual leaderboard |
| **School Coordinator** | `school_coordinator` | Create classes, add students, record runs for each student, see class history and the school leaderboard |
| **Community Leader** | `community_leader` | Create teams, add participants, record runs for each participant, see team history and the community leaderboard |

- **My Portals hub**: users who hold more than one role land on a page that lists every portal they can open.
- **Role-aware login redirects**: after login, a user goes straight to their own dashboard, or to the portal hub if they have more than one role. Local `redirect_to` URLs are honoured, and external ones are ignored.
- **Protected dashboards**: logged-out visitors are sent to the login page. Users without the matching role are redirected to a dashboard they can access.

### Paid sign-up → automatic role assignment
- The three participation tiers (Individual, School/College and Team/Community) are WooCommerce products, with Stripe payments and subscription support.
- When an order moves to processing or completed, a hook maps the purchased product to its role. The plugin then gives the user that role, saves their dashboard URL and redirects them there after checkout.
- The cart allows **only one participation service** at a time.

### Run tracking and leaderboards
- Every run entry records the **date and time, the number of laps (validated to 1–100), an observer/witness and optional notes**.
- Leaderboards rank participants by **total laps**. They also show the number of entries, the average laps per entry and the date of the last run.
- School and community leaderboards can be filtered by coordinator, class or team.
- Each dashboard shows a summary: classes or teams, students or participants, total entries and total laps.
- After each new entry, the plugin clears the LiteSpeed cache for that dashboard so new results show up straight away.

### Accounts
- Registration, login, password reset and profile pages run on WP User Manager, with custom account tabs (My Runs, My Team, Team Runs).
- **Order History** and **Payment History** tabs inside the account area show the user's WooCommerce orders.
- The account and profile pages have their own custom styling.

---

## Architecture

```
┌──────────────────────────────────────────────────────────────┐
│  Front end: WordPress (Astra) + Elementor pages              │
│  Dashboards = shortcodes rendering vanilla-JS tabbed SPAs    │
│  [mrun_individual_dashboard] [mrun_school_dashboard]         │
│  [mrun_community_dashboard]  [mrun_portals]                  │
└──────────────────────────┬───────────────────────────────────┘
                           │ fetch() + X-WP-Nonce
┌──────────────────────────▼───────────────────────────────────┐
│  REST API  /wp-json/20mrun/v1/...                            │
│  permission_callback = logged-in user; all queries scoped    │
│  to the current coordinator/leader; $wpdb->prepare() SQL     │
└──────────────────────────┬───────────────────────────────────┘
                           │
┌──────────────────────────▼───────────────────────────────────┐
│  MySQL                                                       │
│  Individual: Fluent Forms submissions (form 5)               │
│  School:     wp_mrun_classes / wp_mrun_students /            │
│              wp_mrun_school_entries                          │
│  Community:  wp_mrun_teams / wp_mrun_participants /          │
│              wp_mrun_community_entries                       │
└──────────────────────────────────────────────────────────────┘
          ▲
          │ woocommerce_order_status_* hooks → add_role()
┌─────────┴──────────────┐
│ WooCommerce + Stripe   │
└────────────────────────┘
```

### REST API (`20mrun/v1`)

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/leaderboard` | Individual leaderboard (public) |
| GET | `/my-history` | The current runner's entries |
| POST | `/submit-entry` | Log an individual run |
| GET / POST | `/school/classes` | List or create classes |
| DELETE | `/school/classes/{id}` | Delete a class, with its students and entries |
| GET / POST | `/school/students` | List or create students (filter by `class_id`) |
| DELETE | `/school/students/{id}` | Delete a student and their entries |
| POST | `/school/submit-entry` | Log a run for a student |
| GET | `/school/history` | The coordinator's entries (filter by `class_id`) |
| GET | `/school/leaderboard` | School leaderboard (public; filter by `coordinator_id` and `class_id`) |
| GET | `/school/stats` | Dashboard summary counts |
| — | `/community/...` | Same set for teams and participants |

### Custom capabilities
Each role is created with its own `mrun_*` capabilities, for example `mrun_submit_run`, `mrun_view_leaderboard`, `mrun_manage_team`, `mrun_invite_members`, `mrun_export_team_data` and `mrun_post_group_updates`. Coordinator and leader roles build on the runner's capabilities and add team-management ones.

---

## Repository Structure

```
.
├── README.md
└── plugin/
    └── 20mrun-role-plugin/
        └── 20mrun_role_plugin.php   # The custom WordPress plugin (roles, REST API, tables, dashboards)
```

### Installing the plugin
1. Copy `plugin/20mrun-role-plugin/` into `wp-content/plugins/` on a WordPress 6.x site (PHP 8.1+).
2. Install and activate **WooCommerce**, **WP User Manager** and **Fluent Forms**.
3. Activate **20m Run - Role Assignment & Capabilities**. The plugin creates the roles when it is activated, and it creates the custom tables on `init`.
4. Create pages with these slugs: `individual-dashboard`, `school-dashboard`, `community-dashboard` and `my-portals`. Add the matching shortcode to each page.
5. Update the product IDs in `mrun_get_product_role_map()` so they match your WooCommerce participation products.

---

## Tech Stack

| Layer | Technology |
|---|---|
| CMS / platform | WordPress 6.9, PHP 8.1, MySQL |
| Theme and layout | Astra, Elementor, Ultimate Addons for Elementor |
| Custom code | WordPress plugin (PHP): roles, REST API, `dbDelta` tables, shortcodes; vanilla JavaScript dashboards |
| Commerce | WooCommerce, WooCommerce Stripe Gateway, Subscriptions for WooCommerce |
| Users | WP User Manager |
| Forms | Fluent Forms Pro (individual entries, contact, registration) |
| Performance | LiteSpeed Cache, image optimisation (WebP/AVIF) |
| SEO / email | SureRank SEO, SMTP email deliverability |
| Backups | UpdraftPlus, Backuply |

## Site Map

```
Home ─ Services ─ About Us ─ Contact Us ─ FAQ
│
├── Register / Log In / Portal Login / Portal Register / Lost Password
├── My Portals
├── Individual: Dashboard · Entry Form · Run History · Leaderboard
├── School:     Dashboard · Entry Form · History · Leaderboard
├── Community:  Dashboard
├── Account (Order History · Payment History) · Profile
├── Cart · Checkout
└── Privacy Policy · Terms and Conditions · Disclaimer
```

## Client

**Miller Health**: *"A Miller Health initiative."* The aim is to help individuals and communities take up active lifestyles. The challenge is open to participants from Grade 4 upwards.

## Author

**Piyush Dhall**: Software Engineer
- Portfolio: [piyushdhall.com](https://piyushdhall.com)
- GitHub: [@piyushdhall04](https://github.com/piyushdhall04)
