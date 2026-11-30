<?php
/**
 * Plugin Name: 20m Run - Role Assignment & Capabilities
 * Description: Creates custom roles with capabilities, assigns roles on WooCommerce purchase, integrates with WP User Manager, and redirects users to role-specific dashboards.
 * Version: 2.1
 * Author: 20m Run
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// -------------------------------------------------------
// BYPASS REST AUTH FOR OUR CUSTOM ENDPOINTS
// -------------------------------------------------------
add_filter('rest_authentication_errors', function($result) {
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $allowed = [
        '20mrun/v1/leaderboard', '20mrun/v1/submit-entry', '20mrun/v1/my-history',
        '20mrun/v1/school/classes', '20mrun/v1/school/students',
        '20mrun/v1/school/submit-entry', '20mrun/v1/school/history',
        '20mrun/v1/school/leaderboard', '20mrun/v1/school/stats',
        '20mrun/v1/community/teams', '20mrun/v1/community/participants',
        '20mrun/v1/community/submit-entry', '20mrun/v1/community/history',
        '20mrun/v1/community/leaderboard', '20mrun/v1/community/stats',
    ];
    foreach ($allowed as $route) {
        if (strpos($uri, $route) !== false) return null;
    }
    return $result;
});

// -------------------------------------------------------
// DISABLE WPAUTOP ON AUTH PAGES (prevents shortcode stripping)
// -------------------------------------------------------
add_action('template_redirect', function() {
    $auth_slugs = ['log-in', 'portal-login', 'portal-register', 'lost-password', 'register', 'password-reset', 'my-portals', 'account', 'profile'];
    global $post;
    if (!$post) return;
    if (in_array($post->post_name, $auth_slugs)) {
        remove_filter('the_content', 'wpautop');
        remove_filter('the_content', 'wptexturize');
    }
});

// -------------------------------------------------------
// INJECT NONCE + USER STATE INTO EVERY PAGE
// -------------------------------------------------------
add_action('wp_head', function() {
    $logged_in = is_user_logged_in();
    $nonce     = $logged_in ? wp_create_nonce('wp_rest') : '';
    $user_id   = $logged_in ? get_current_user_id() : 0;
    echo '<script>
        var MRUN_LOGGED_IN = ' . ($logged_in ? 'true' : 'false') . ';
        var MRUN_NONCE     = "' . esc_js($nonce) . '";
        var MRUN_USER_ID   = ' . intval($user_id) . ';
    </script>';
});

// -------------------------------------------------------
// 1. REGISTER CUSTOM ROLES
// -------------------------------------------------------
function mrun_register_roles() {
    add_role('individual_runner', 'Individual Runner', array(
        'read'                    => true,
        'mrun_submit_run'         => true,
        'mrun_view_own_runs'      => true,
        'mrun_view_leaderboard'   => true,
        'mrun_view_own_badges'    => true,
        'mrun_edit_own_profile'   => true,
        'mrun_view_own_dashboard' => true,
    ));
    add_role('school_coordinator', 'School Coordinator', array(
        'read'                        => true,
        'mrun_submit_run'             => true,
        'mrun_view_own_runs'          => true,
        'mrun_view_leaderboard'       => true,
        'mrun_view_own_badges'        => true,
        'mrun_edit_own_profile'       => true,
        'mrun_view_own_dashboard'     => true,
        'mrun_manage_team'            => true,
        'mrun_view_team_runs'         => true,
        'mrun_view_team_dashboard'    => true,
        'mrun_invite_members'         => true,
        'mrun_view_group_leaderboard' => true,
        'mrun_export_team_data'       => true,
    ));
    add_role('community_leader', 'Community Leader', array(
        'read'                          => true,
        'mrun_submit_run'               => true,
        'mrun_view_own_runs'            => true,
        'mrun_view_leaderboard'         => true,
        'mrun_view_own_badges'          => true,
        'mrun_edit_own_profile'         => true,
        'mrun_view_own_dashboard'       => true,
        'mrun_manage_team'              => true,
        'mrun_view_team_runs'           => true,
        'mrun_view_community_dashboard' => true,
        'mrun_invite_members'           => true,
        'mrun_view_group_leaderboard'   => true,
        'mrun_export_team_data'         => true,
        'mrun_post_group_updates'       => true,
        'mrun_view_member_profiles'     => true,
    ));
}
register_activation_hook(__FILE__, 'mrun_register_roles');
add_action('init', function() {
    if (!get_role('individual_runner') || !get_role('school_coordinator') || !get_role('community_leader')) {
        mrun_register_roles();
    }
});

// -------------------------------------------------------
// 2. PRODUCT → ROLE + DASHBOARD MAPPING
// -------------------------------------------------------
function mrun_get_product_role_map() {
    return array(
        2218 => array('role' => 'individual_runner',  'dashboard' => '/individual-dashboard/'),
        2219 => array('role' => 'school_coordinator', 'dashboard' => '/school-dashboard/'),
        2220 => array('role' => 'community_leader',   'dashboard' => '/community-dashboard/'),
    );
}

// -------------------------------------------------------
// 3. ASSIGN ROLE ON PURCHASE
// -------------------------------------------------------
add_action('woocommerce_order_status_completed',  'mrun_assign_role_on_purchase');
add_action('woocommerce_order_status_processing', 'mrun_assign_role_on_purchase');

function mrun_assign_role_on_purchase($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) return;
    $user_id = $order->get_user_id();
    if (!$user_id) return;
    $user     = new WP_User($user_id);
    $role_map = mrun_get_product_role_map();
    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        if (isset($role_map[$product_id])) {
            $user->add_role($role_map[$product_id]['role']);
            update_user_meta($user_id, 'mrun_dashboard_url', $role_map[$product_id]['dashboard']);
            update_user_meta($user_id, 'mrun_product_id', $product_id);
        }
    }
}

// -------------------------------------------------------
// 4. REDIRECT AFTER CHECKOUT
// -------------------------------------------------------
add_action('woocommerce_thankyou', 'mrun_redirect_after_order');
function mrun_redirect_after_order($order_id) {
    if (!is_user_logged_in()) return;
    $dashboard = get_user_meta(get_current_user_id(), 'mrun_dashboard_url', true);
    if ($dashboard) {
        wp_safe_redirect(home_url($dashboard));
        exit;
    }
}

// -------------------------------------------------------
// 5. REDIRECT ON LOGIN (WPUM + WP fallback)
// -------------------------------------------------------

/**
 * Core redirect logic — shared by WPUM filter and wp_login action.
 * - Multiple portal roles  → /my-portals/
 * - Single portal role     → that role's dashboard
 * - No portal role         → fallback (account page or passed-in URL)
 */
function mrun_get_login_redirect($user, $fallback_url = '') {
    // Honour explicit redirect_to from URL/POST before applying role-based logic
    $explicit = '';
    if (!empty($_REQUEST['redirect_to'])) {
        $explicit = wp_unslash($_REQUEST['redirect_to']);
    }
    if ($explicit) {
        $parsed = parse_url($explicit);
        $home   = parse_url(home_url());
        $is_local = empty($parsed['host']) || $parsed['host'] === $home['host'];
        if ($is_local) {
            return empty($parsed['host']) ? home_url(ltrim($explicit, '/')) : $explicit;
        }
    }

    $portal_roles = array('individual_runner', 'school_coordinator', 'community_leader');
    $user_portal_roles = array_intersect($portal_roles, (array) $user->roles);

    if (count($user_portal_roles) > 1) {
        return home_url('/my-portals/');
    }

    $role_dashboards = array(
        'individual_runner'  => '/individual-dashboard/',
        'school_coordinator' => '/school-dashboard/',
        'community_leader'   => '/community-dashboard/',
    );

    foreach ($role_dashboards as $role => $dashboard) {
        if (in_array($role, (array) $user->roles)) {
            return home_url($dashboard);
        }
    }

    return $fallback_url ?: home_url('/my-portals/');
}

// WPUM login form filter
add_filter('wpum_login_redirect', 'mrun_wpum_login_redirect', 99, 3);
function mrun_wpum_login_redirect($redirect_url, $user, $form) {
    if (!$user || is_wp_error($user)) return $redirect_url;
    return mrun_get_login_redirect($user, $redirect_url);
}

// Fallback: wp_login action fires for ALL login methods (WPUM, WooCommerce, wp-login.php)
add_action('wp_login', 'mrun_wp_login_redirect', 10, 2);
function mrun_wp_login_redirect($user_login, $user) {
    // Only redirect on front-end login (not admin logins)
    if (is_admin()) return;

    $redirect = mrun_get_login_redirect($user);

    wp_safe_redirect($redirect);
    exit;
}

// -------------------------------------------------------
// 6. PROTECT DASHBOARD PAGES
// -------------------------------------------------------
add_action('template_redirect', 'mrun_protect_dashboards');
function mrun_protect_dashboards() {
    global $post;
    if (!$post) return;
    $protected = array(
        'individual-dashboard' => 'individual_runner',
        'school-dashboard'     => 'school_coordinator',
        'community-dashboard'  => 'community_leader',
    );
    $slug = $post->post_name;
    if (!isset($protected[$slug])) return;
    if (!is_user_logged_in()) {
        wp_safe_redirect(home_url('/log-in/?redirect_to=' . urlencode(get_permalink())));
        exit;
    }
    $user = wp_get_current_user();
    if (in_array($protected[$slug], (array) $user->roles)) return;
    $role_dashboards = array(
        'individual_runner'  => '/individual-dashboard/',
        'school_coordinator' => '/school-dashboard/',
        'community_leader'   => '/community-dashboard/',
    );
    foreach ($role_dashboards as $role => $dashboard) {
        if (in_array($role, (array) $user->roles)) {
            wp_safe_redirect(home_url($dashboard));
            exit;
        }
    }
    wp_safe_redirect(home_url('/'));
    exit;
}

// -------------------------------------------------------
// 7. WPUM PROFILE TABS
// -------------------------------------------------------
add_filter('wpum_account_page_tabs', 'mrun_add_dashboard_tab');
function mrun_add_dashboard_tab($tabs) {
    if (!is_user_logged_in()) return $tabs;
    $user = wp_get_current_user();
    if (in_array('individual_runner', (array) $user->roles)) {
        $tabs['my_runs'] = array('title' => 'My Runs', 'priority' => 10);
    }
    if (in_array('school_coordinator', (array) $user->roles) || in_array('community_leader', (array) $user->roles)) {
        $tabs['my_team']   = array('title' => 'My Team',   'priority' => 10);
        $tabs['team_runs'] = array('title' => 'Team Runs', 'priority' => 20);
    }
    return $tabs;
}

// -------------------------------------------------------
// 8. DEACTIVATION
// -------------------------------------------------------
register_deactivation_hook(__FILE__, function() {
    remove_role('individual_runner');
    remove_role('school_coordinator');
    remove_role('community_leader');
});

// -------------------------------------------------------
// INDIVIDUAL REST API ENDPOINTS
// -------------------------------------------------------
add_action('rest_api_init', function() {
    register_rest_route('20mrun/v1', '/leaderboard', [
        'methods'             => 'GET',
        'callback'            => 'mrun_leaderboard_data',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('20mrun/v1', '/my-history', [
        'methods'             => 'GET',
        'callback'            => 'mrun_my_history',
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);
    register_rest_route('20mrun/v1', '/submit-entry', [
        'methods'             => 'POST',
        'callback'            => 'mrun_submit_entry',
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);
});

function mrun_get_submissions_table() {
    global $wpdb;
    return $wpdb->prefix . 'fluentform_submissions';
}

function mrun_get_entry_details_table() {
    global $wpdb;
    return $wpdb->prefix . 'fluentform_entry_details';
}

function mrun_leaderboard_data() {
    global $wpdb;
    $table   = mrun_get_submissions_table();
    $form_id = 5;

    $entries = $wpdb->get_results($wpdb->prepare(
        "SELECT e.id, e.user_id, e.response, e.created_at, u.display_name
         FROM `{$table}` e
         LEFT JOIN {$wpdb->users} u ON u.ID = e.user_id
         WHERE e.form_id = %d
         ORDER BY e.created_at ASC",
        $form_id
    ), ARRAY_A);

    if (empty($entries)) return rest_ensure_response([]);

    $map = [];
    foreach ($entries as $entry) {
        $resp = json_decode($entry['response'], true) ?: [];
        $laps = floatval($resp['numeric_field'] ?? 0);
        if ($laps <= 0) continue;
        $uid  = $entry['user_id'] ?: 'guest_' . $entry['id'];
        $name = $entry['display_name'] ?: ($resp['names'] ?? $resp['name'] ?? $resp['full_name'] ?? 'Runner #' . $uid);
        if (!isset($map[$uid])) {
            $map[$uid] = ['uid' => $uid, 'name' => $name, 'laps' => 0, 'entries' => 0, 'last' => '', 'avg' => 0];
        }
        $map[$uid]['laps']    += $laps;
        $map[$uid]['entries'] += 1;
        $map[$uid]['avg']      = round($map[$uid]['laps'] / $map[$uid]['entries'], 1);
        if ($entry['created_at'] > $map[$uid]['last']) {
            $map[$uid]['last'] = $entry['created_at'];
        }
    }

    usort($map, function($a, $b) { return $b['laps'] - $a['laps']; });
    return rest_ensure_response(array_values($map));
}

function mrun_my_history() {
    global $wpdb;
    $table   = mrun_get_submissions_table();
    $user_id = get_current_user_id();
    $form_id = 5;

    $entries = $wpdb->get_results($wpdb->prepare(
        "SELECT id, response, created_at
         FROM `{$table}`
         WHERE form_id = %d AND user_id = %d
         ORDER BY created_at DESC",
        $form_id, $user_id
    ), ARRAY_A);

    $result = [];
    foreach ($entries as $entry) {
        $resp  = json_decode($entry['response'], true) ?: [];
        $laps  = floatval($resp['numeric_field'] ?? 0);
        $input = $resp['input_text'] ?? '';
        $notes = '';
        if (strpos($input, ' | ') !== false) {
            $parts = explode(' | ', $input, 2);
            $notes = $parts[1] ?? '';
        }
        $result[] = [
            'id'    => $entry['id'],
            'date'  => substr($entry['created_at'], 0, 10),
            'laps'  => $laps,
            'notes' => $notes,
        ];
    }
    return rest_ensure_response($result);
}

function mrun_submit_entry(WP_REST_Request $request) {
    global $wpdb;

    $user_id  = get_current_user_id();
    $datetime = sanitize_text_field($request->get_param('datetime'));
    $laps     = intval($request->get_param('laps'));
    $observer = sanitize_text_field($request->get_param('observer'));
    $notes    = sanitize_text_field($request->get_param('notes'));

    if (!$datetime || !$laps || !$observer)
        return new WP_Error('missing_fields', 'Required fields are missing.', ['status' => 400]);
    if ($laps < 1 || $laps > 100)
        return new WP_Error('invalid_laps', 'Laps must be between 1 and 100.', ['status' => 400]);

    $table         = mrun_get_submissions_table();
    $details_table = mrun_get_entry_details_table();
    $form_id       = 5;
    $now           = current_time('mysql');

    $response = json_encode([
        'datetime'      => $datetime,
        'numeric_field' => (string) $laps,
        'input_text'    => $observer . ($notes ? ' | ' . $notes : ''),
    ]);

    $last_serial = $wpdb->get_var($wpdb->prepare(
        "SELECT MAX(serial_number) FROM `{$table}` WHERE form_id = %d", $form_id
    ));

    $inserted = $wpdb->insert($table, [
        'form_id'       => $form_id,
        'serial_number' => intval($last_serial) + 1,
        'response'      => $response,
        'source_url'    => home_url('/individual-dashboard/'),
        'user_id'       => $user_id,
        'status'        => 'read',
        'is_favourite'  => 0,
        'browser'       => '',
        'device'        => '',
        'ip'            => sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? ''),
        'created_at'    => $now,
        'updated_at'    => $now,
    ]);

    if ($inserted === false)
        return new WP_Error('db_error', 'Failed to save entry: ' . $wpdb->last_error, ['status' => 500]);

    $submission_id = $wpdb->insert_id;

    foreach ([
        ['datetime',      $datetime],
        ['numeric_field', (string) $laps],
        ['input_text',    $observer . ($notes ? ' | ' . $notes : '')],
    ] as $field) {
        $wpdb->insert($details_table, [
            'form_id'        => $form_id,
            'submission_id'  => $submission_id,
            'field_name'     => $field[0],
            'sub_field_name' => '',
            'field_value'    => $field[1],
        ]);
    }

    // Purge LiteSpeed cache
    do_action('litespeed_purge_url', home_url('/individual-dashboard/'));

    return rest_ensure_response(['success' => true, 'id' => $submission_id]);
}

// -------------------------------------------------------
// INDIVIDUAL DASHBOARD SHORTCODE (tabbed)
// -------------------------------------------------------
add_shortcode('mrun_individual_dashboard', function() {
    if (!is_user_logged_in()) { wp_safe_redirect(home_url('/log-in/')); exit; }
    $user       = wp_get_current_user();
    $first_name = $user->first_name ?: $user->display_name;
    $uid        = get_current_user_id();
    ob_start(); ?>
<style>
.id-wrap{max-width:960px;margin:0 auto;padding:20px 20px 60px;font-family:inherit}
.id-hero{background:linear-gradient(135deg,#1a1a2e,#16213e,#0f3460);border-radius:16px;padding:28px 36px;margin-bottom:22px;color:#fff;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
.id-hero h1{font-size:1.45rem;font-weight:700;margin:0 0 4px}
.id-hero p{margin:0;opacity:.7;font-size:.88rem}
.id-hero-badge{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.2);border-radius:50px;padding:6px 16px;font-size:.8rem;font-weight:500;white-space:nowrap}
.id-tabs{display:flex;background:#fff;border-radius:12px;border:1px solid #eee;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.06);margin-bottom:24px;flex-wrap:wrap}
.id-tab{flex:1;padding:13px 10px;text-align:center;font-size:.82rem;font-weight:500;color:#888;cursor:pointer;border:none;background:none;border-bottom:3px solid transparent;transition:all .15s;white-space:nowrap;min-width:80px}
.id-tab:hover{color:#4f46e5;background:#f9f8ff}
.id-tab.active{color:#4f46e5;border-bottom-color:#4f46e5;background:#f5f3ff}
.id-tab-icon{display:block;font-size:1.1rem;margin-bottom:2px}
.id-panel{display:none}.id-panel.active{display:block}
.id-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-bottom:22px}
.id-stat{background:#fff;border-radius:12px;padding:18px 16px;box-shadow:0 2px 12px rgba(0,0,0,.07);text-align:center;position:relative;overflow:hidden}
.id-stat::before{content:'';position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg,#4f46e5,#7c3aed)}
.id-stat-n{font-size:1.7rem;font-weight:700;color:#1a1a2e}
.id-stat-l{font-size:.72rem;color:#888;text-transform:uppercase;letter-spacing:.05em;margin-top:4px}
.id-action-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:22px}
.id-action-card{background:#fff;border-radius:12px;border:1px solid #eee;padding:18px 16px;box-shadow:0 2px 10px rgba(0,0,0,.05);cursor:pointer;transition:transform .15s,box-shadow .15s;text-align:center}
.id-action-card:hover{transform:translateY(-2px);box-shadow:0 6px 20px rgba(0,0,0,.1)}
.id-action-card-icon{font-size:1.8rem;margin-bottom:8px}
.id-action-card-title{font-size:.9rem;font-weight:600;color:#1a1a2e;margin:0 0 4px}
.id-action-card-desc{font-size:.78rem;color:#999;margin:0}
.id-box{background:#fff;border-radius:12px;border:1px solid #eee;box-shadow:0 2px 10px rgba(0,0,0,.05);margin-bottom:20px;overflow:hidden}
.id-box-head{padding:14px 18px;border-bottom:1px solid #f0f0f0;display:flex;align-items:center;justify-content:space-between}
.id-box-title{font-size:.9rem;font-weight:600;color:#1a1a2e}
.id-table-wrap{overflow-x:auto}
.id-table{width:100%;border-collapse:collapse}
.id-table thead th{padding:10px 16px;text-align:left;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:#aaa;background:#fafafa;border-bottom:1px solid #f0f0f0}
.id-table tbody td{padding:11px 16px;font-size:.86rem;border-bottom:1px solid #f7f7f7;color:#444}
.id-table tbody tr:last-child td{border-bottom:none}
.id-table tbody tr:hover td{background:#fafafa}
.id-pill{display:inline-block;background:linear-gradient(90deg,#4f46e5,#7c3aed);color:#fff;font-weight:600;padding:2px 9px;border-radius:20px;font-size:.78rem}
.id-rank{display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:50%;font-weight:700;font-size:.85rem}
.id-r1{background:linear-gradient(135deg,#FFD700,#FFA500);color:#fff}
.id-r2{background:linear-gradient(135deg,#C0C0C0,#A0A0A0);color:#fff}
.id-r3{background:linear-gradient(135deg,#CD7F32,#A0522D);color:#fff}
.id-ro{background:#f0f0f0;color:#555}
.id-you{background:#4f46e5;color:#fff;font-size:.7rem;padding:2px 7px;border-radius:20px;margin-left:6px}
.id-laps-n{font-weight:700;color:#4f46e5}
.id-empty,.id-loading{text-align:center;padding:36px;color:#bbb;font-size:.88rem}
.id-form-wrap{max-width:520px;margin:0 auto}
.id-form-card{background:#fff;border-radius:14px;border:1px solid #e5e5e5;padding:28px 30px;box-shadow:0 2px 16px rgba(0,0,0,.07)}
.id-form-title{font-size:1.05rem;font-weight:700;color:#1a1a2e;margin:0 0 20px}
.id-fg{margin-bottom:15px}
.id-fl{display:block;font-size:11px;font-weight:600;color:#666;margin-bottom:5px;text-transform:uppercase;letter-spacing:.05em}
.id-fi{width:100%;padding:9px 12px;border:1px solid #ddd;border-radius:8px;font-size:14px;background:#fff;color:#222;box-sizing:border-box}
.id-fi:focus{outline:none;border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.12)}
.id-frow{display:flex;gap:12px}.id-frow .id-fg{flex:1}
.id-submit-btn{width:100%;padding:11px;background:#4f46e5;color:#fff;font-size:14px;font-weight:500;border:none;border-radius:8px;cursor:pointer;margin-top:4px}
.id-submit-btn:disabled{opacity:.5;cursor:not-allowed}
.id-submit-btn:hover:not(:disabled){background:#3730a3}
.id-form-ok{margin-top:12px;padding:10px 14px;border-radius:8px;font-size:13px;text-align:center;background:#f0fff4;color:#276749;border:1px solid #9ae6b4;display:none}
.id-form-er{margin-top:12px;padding:10px 14px;border-radius:8px;font-size:13px;text-align:center;background:#fff5f5;color:#c53030;border:1px solid #fc8181;display:none}
.id-req{color:#e53e3e}.id-opt{color:#aaa;font-weight:400;font-size:11px;margin-left:4px;text-transform:none}
@media(max-width:600px){.id-hero{padding:20px 18px}.id-hero h1{font-size:1.2rem}.id-tab{font-size:.75rem;padding:11px 6px}}
</style>

<div class="id-wrap">
  <div class="id-hero">
    <div>
      <h1>Welcome back, <?php echo esc_html($first_name); ?>! &#x1F44B;</h1>
      <p>Track your runs, climb the leaderboard, and smash your goals.</p>
    </div>
    <div class="id-hero-badge">&#x1F3C3; Individual Runner</div>
  </div>

  <div class="id-tabs">
    <button class="id-tab active" onclick="idTab('dashboard')"><span class="id-tab-icon">&#x1F4CA;</span>Dashboard</button>
    <button class="id-tab" onclick="idTab('log')"><span class="id-tab-icon">&#x1F4DD;</span>Log Entry</button>
    <button class="id-tab" onclick="idTab('history')"><span class="id-tab-icon">&#x1F4CB;</span>History</button>
    <button class="id-tab" onclick="idTab('leaderboard')"><span class="id-tab-icon">&#x1F3C6;</span>Leaderboard</button>
  </div>

  <!-- DASHBOARD TAB -->
  <div class="id-panel active" id="id-panel-dashboard">
    <div class="id-stats">
      <div class="id-stat"><div class="id-stat-n" id="id-st-entries">&mdash;</div><div class="id-stat-l">Total Entries</div></div>
      <div class="id-stat"><div class="id-stat-n" id="id-st-laps">&mdash;</div><div class="id-stat-l">Total Laps</div></div>
      <div class="id-stat"><div class="id-stat-n" id="id-st-avg">&mdash;</div><div class="id-stat-l">Avg Laps/Entry</div></div>
      <div class="id-stat"><div class="id-stat-n" id="id-st-best">&mdash;</div><div class="id-stat-l">Best Entry</div></div>
      <div class="id-stat"><div class="id-stat-n" id="id-st-rank">&mdash;</div><div class="id-stat-l">My Rank</div></div>
    </div>
    <div class="id-action-cards">
      <div class="id-action-card" onclick="idTab('log')">
        <div class="id-action-card-icon">&#x1F4DD;</div>
        <p class="id-action-card-title">Log a Run</p>
        <p class="id-action-card-desc">Record today's laps and observer</p>
      </div>
      <div class="id-action-card" onclick="idTab('history')">
        <div class="id-action-card-icon">&#x1F4CB;</div>
        <p class="id-action-card-title">My History</p>
        <p class="id-action-card-desc">Browse all your past entries</p>
      </div>
      <div class="id-action-card" onclick="idTab('leaderboard')">
        <div class="id-action-card-icon">&#x1F3C6;</div>
        <p class="id-action-card-title">Leaderboard</p>
        <p class="id-action-card-desc">See your rank among all runners</p>
      </div>
    </div>
    <div class="id-box">
      <div class="id-box-head">
        <span class="id-box-title">&#x1F550; Recent Entries</span>
        <button style="background:none;border:none;color:#4f46e5;font-size:.82rem;cursor:pointer" onclick="idTab('history')">View all &rarr;</button>
      </div>
      <div class="id-table-wrap">
        <table class="id-table">
          <thead><tr><th>#</th><th>Date</th><th>Laps</th><th>Notes</th></tr></thead>
          <tbody id="id-recent-body"><tr><td colspan="4" class="id-loading">&#x23F3; Loading...</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- LOG ENTRY TAB -->
  <div class="id-panel" id="id-panel-log">
    <div class="id-form-wrap">
      <div class="id-form-card">
        <p class="id-form-title">&#x1F4DD; Record Class Result</p>
        <div class="id-frow">
          <div class="id-fg"><label class="id-fl">Date <span class="id-req">*</span></label><input class="id-fi" type="date" id="id-log-date"></div>
          <div class="id-fg"><label class="id-fl">Time <span class="id-req">*</span></label><input class="id-fi" type="time" id="id-log-time"></div>
        </div>
        <div class="id-fg"><label class="id-fl">No. of Laps <span class="id-req">*</span></label><input class="id-fi" type="number" id="id-log-laps" min="1" max="100" placeholder="Laps completed"></div>
        <div class="id-fg"><label class="id-fl">Observed By <span class="id-req">*</span></label><input class="id-fi" type="text" id="id-log-obs" placeholder="Observer name"></div>
        <div class="id-fg"><label class="id-fl">Notes <span class="id-opt">(optional)</span></label><input class="id-fi" type="text" id="id-log-notes" placeholder="Any notes..."></div>
        <button class="id-submit-btn" id="id-log-btn" onclick="idSubmitEntry()">Submit Entry</button>
        <div class="id-form-ok" id="id-log-ok">&#10003; Run logged! Stats updated.</div>
        <div class="id-form-er" id="id-log-er"></div>
      </div>
    </div>
  </div>

  <!-- HISTORY TAB -->
  <div class="id-panel" id="id-panel-history">
    <div class="id-box">
      <div class="id-box-head"><span class="id-box-title">&#x1F4CB; My Run History</span></div>
      <div class="id-table-wrap">
        <table class="id-table">
          <thead><tr><th>#</th><th>Date</th><th>Laps</th><th>Notes</th></tr></thead>
          <tbody id="id-history-body"><tr><td colspan="4" class="id-loading">&#x23F3; Loading...</td></tr></tbody>
        </table>
      </div>
      <div style="text-align:right;font-size:.72rem;color:#aaa;padding:10px 16px" id="id-hist-updated"></div>
    </div>
  </div>

  <!-- LEADERBOARD TAB -->
  <div class="id-panel" id="id-panel-leaderboard">
    <div class="id-box">
      <div class="id-box-head"><span class="id-box-title">&#x1F3C6; Individual Leaderboard</span></div>
      <div class="id-table-wrap">
        <table class="id-table">
          <thead><tr><th style="width:50px">Rank</th><th>Runner</th><th>Total Laps</th><th>Avg Laps</th><th>Entries</th><th>Last Entry</th></tr></thead>
          <tbody id="id-lb-body"><tr><td colspan="6" class="id-loading">&#x23F3; Loading...</td></tr></tbody>
        </table>
      </div>
      <div style="text-align:right;font-size:.72rem;color:#aaa;padding:10px 16px" id="id-lb-updated"></div>
    </div>
  </div>
</div>

<script>
(function(){
  var nc=(typeof MRUN_NONCE!=='undefined')?MRUN_NONCE:'';
  var uid=<?php echo intval($uid); ?>;

  function esc(s){if(!s)return'';return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

  window.idTab=function(name){
    document.querySelectorAll('.id-tab').forEach(function(t){t.classList.remove('active');});
    document.querySelectorAll('.id-panel').forEach(function(p){p.classList.remove('active');});
    var map={dashboard:0,log:1,history:2,leaderboard:3};
    var tabs=document.querySelectorAll('.id-tab');
    if(tabs[map[name]]) tabs[map[name]].classList.add('active');
    var panel=document.getElementById('id-panel-'+name);
    if(panel) panel.classList.add('active');
    if(name==='history') idLoadHistory();
    if(name==='leaderboard') idLoadLeaderboard();
  };

  // Init date/time
  (function(){
    var p=function(n){return String(n).padStart(2,'0');};
    function today(){var n=new Date();return n.getFullYear()+'-'+p(n.getMonth()+1)+'-'+p(n.getDate());}
    function nowt(){var n=new Date();return p(n.getHours())+':'+p(n.getMinutes());}
    var de=document.getElementById('id-log-date'),te=document.getElementById('id-log-time');
    de.value=today();de.max=today();te.value=nowt();te.max=nowt();
    de.addEventListener('change',function(){
      if(de.value===today()){te.max=nowt();if(te.value>nowt())te.value=nowt();}else te.max='';
    });
  })();

  // Load stats + recent entries
  function loadStatsAndRecent(){
    if(!nc) return;
    fetch('/wp-json/20mrun/v1/my-history',{credentials:'include',headers:{'X-WP-Nonce':nc}})
    .then(function(r){return r.json();})
    .then(function(data){
      data=Array.isArray(data)?data:[];
      var tl=data.reduce(function(s,e){return s+e.laps;},0);
      var best=data.length?Math.max.apply(null,data.map(function(e){return e.laps;})):0;
      document.getElementById('id-st-entries').textContent=data.length;
      document.getElementById('id-st-laps').textContent=tl.toLocaleString();
      document.getElementById('id-st-avg').textContent=data.length?(tl/data.length).toFixed(1):'0';
      document.getElementById('id-st-best').textContent=best;
      var tbody=document.getElementById('id-recent-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="4" class="id-empty">No runs yet — log your first entry!</td></tr>';return;}
      tbody.innerHTML=data.slice(0,10).map(function(e,i){
        return '<tr><td style="color:#aaa;font-size:.8rem">'+(i+1)+'</td><td>'+esc(e.date)+'</td>'
          +'<td><span class="id-pill">'+e.laps+' laps</span></td>'
          +'<td style="color:#777">'+(e.notes?esc(e.notes):'<span style="color:#ddd">&mdash;</span>')+'</td></tr>';
      }).join('');
    }).catch(function(){});
  }

  // Load rank
  function loadRank(){
    fetch('/wp-json/20mrun/v1/leaderboard',{credentials:'same-origin'})
    .then(function(r){return r.json();})
    .then(function(data){
      if(!Array.isArray(data)){document.getElementById('id-st-rank').textContent='—';return;}
      var idx=data.findIndex(function(r){return r.uid==uid;});
      document.getElementById('id-st-rank').textContent=idx>=0?'#'+(idx+1):'—';
    }).catch(function(){document.getElementById('id-st-rank').textContent='—';});
  }

  // Submit entry
  window.idSubmitEntry=function(){
    var ok=document.getElementById('id-log-ok'),er=document.getElementById('id-log-er');
    ok.style.display='none';er.style.display='none';
    var de=document.getElementById('id-log-date'),te=document.getElementById('id-log-time');
    var lv=parseInt(document.getElementById('id-log-laps').value)||0;
    var ov=document.getElementById('id-log-obs').value.trim();
    var nv=document.getElementById('id-log-notes').value.trim();
    function showErr(m){er.textContent=m;er.style.display='block';}
    if(!de.value){showErr('Please select a date.');return;}
    if(!te.value){showErr('Please enter a time.');return;}
    if(new Date(de.value+'T'+te.value)>new Date()){showErr('Cannot log a future time.');return;}
    if(!lv||lv<1){showErr('Please enter valid laps.');return;}
    if(!ov){showErr('Please enter an observer name.');return;}
    if(!nc){showErr('Session error — please refresh.');return;}
    var pp=de.value.split('-');
    var dt=pp[2]+'/'+pp[1]+'/'+pp[0]+' '+te.value;
    var btn=document.getElementById('id-log-btn');
    btn.disabled=true;btn.textContent='Submitting...';
    fetch('/wp-json/20mrun/v1/submit-entry',{
      method:'POST',credentials:'include',
      headers:{'Content-Type':'application/json','X-WP-Nonce':nc},
      body:JSON.stringify({datetime:dt,laps:lv,observer:ov,notes:nv})
    })
    .then(function(r){
      var ct=r.headers.get('content-type')||'';
      if(!ct.includes('application/json')) throw new Error('Server error ('+r.status+'). Are you logged in?');
      return r.json().then(function(d){return{ok:r.ok,data:d};});
    })
    .then(function(res){
      if(res.ok&&res.data&&res.data.success){
        ok.style.display='block';
        document.getElementById('id-log-laps').value='';
        document.getElementById('id-log-obs').value='';
        document.getElementById('id-log-notes').value='';
        loadStatsAndRecent();loadRank();
      } else showErr((res.data&&res.data.message)||'Submission failed.');
    })
    .catch(function(e){showErr(e.message);})
    .finally(function(){btn.disabled=false;btn.textContent='Submit Entry';});
  };

  // Full history tab
  window.idLoadHistory=function(){
    if(!nc){document.getElementById('id-history-body').innerHTML='<tr><td colspan="4" class="id-empty">Please log in.</td></tr>';return;}
    fetch('/wp-json/20mrun/v1/my-history',{credentials:'include',headers:{'X-WP-Nonce':nc}})
    .then(function(r){return r.json();})
    .then(function(data){
      data=Array.isArray(data)?data:[];
      var tbody=document.getElementById('id-history-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="4" class="id-empty">No runs yet. Submit your first entry!</td></tr>';return;}
      tbody.innerHTML=data.map(function(e,i){
        return '<tr><td style="color:#aaa;font-size:.8rem">'+(i+1)+'</td><td>'+esc(e.date)+'</td>'
          +'<td><span class="id-pill">'+e.laps+' laps</span></td>'
          +'<td style="color:#777">'+(e.notes?esc(e.notes):'<span style="color:#ddd">&mdash;</span>')+'</td></tr>';
      }).join('');
      document.getElementById('id-hist-updated').textContent='Last updated: '+new Date().toLocaleString();
    }).catch(function(){});
  };

  // Leaderboard tab
  window.idLoadLeaderboard=function(){
    fetch('/wp-json/20mrun/v1/leaderboard',{credentials:'same-origin'})
    .then(function(r){return r.json();})
    .then(function(data){
      data=Array.isArray(data)?data:[];
      var tbody=document.getElementById('id-lb-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="6" class="id-empty">No entries yet.</td></tr>';return;}
      tbody.innerHTML=data.map(function(r,i){
        var rank=i+1;
        var bc=rank===1?'id-r1':rank===2?'id-r2':rank===3?'id-r3':'id-ro';
        var medal=rank===1?'&#x1F947;':rank===2?'&#x1F948;':rank===3?'&#x1F949;':rank;
        var isMe=r.uid&&r.uid==uid;
        var you=isMe?'<span class="id-you">YOU</span>':'';
        var last=r.last?r.last.split(' ')[0]:'&mdash;';
        return '<tr style="'+(isMe?'background:#fffbea':'')+'">'
          +'<td><span class="id-rank '+bc+'">'+medal+'</span></td>'
          +'<td>'+esc(r.name)+you+'</td>'
          +'<td><span class="id-laps-n">'+r.laps+'</span></td>'
          +'<td>'+(r.avg||'—')+'</td>'
          +'<td>'+r.entries+'</td>'
          +'<td>'+last+'</td></tr>';
      }).join('');
      document.getElementById('id-lb-updated').textContent='Last updated: '+new Date().toLocaleString();
    }).catch(function(){});
  };

  loadStatsAndRecent();
  loadRank();
})();
</script>
    <?php return ob_get_clean();
});

// -------------------------------------------------------
// SCHOOL COORDINATOR — DB TABLES
// -------------------------------------------------------
function mrun_create_school_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    dbDelta("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mrun_classes` (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        coordinator_id bigint(20) NOT NULL,
        name varchar(200) NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY coordinator_id (coordinator_id)
    ) {$charset};");

    dbDelta("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mrun_students` (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        class_id bigint(20) NOT NULL,
        coordinator_id bigint(20) NOT NULL,
        name varchar(200) NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY class_id (class_id),
        KEY coordinator_id (coordinator_id)
    ) {$charset};");

    dbDelta("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mrun_school_entries` (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        coordinator_id bigint(20) NOT NULL,
        class_id bigint(20) NOT NULL,
        student_id bigint(20) NOT NULL,
        student_name varchar(200) NOT NULL,
        class_name varchar(200) NOT NULL,
        datetime varchar(50) NOT NULL,
        laps int(11) NOT NULL,
        observer varchar(200) NOT NULL,
        notes text,
        created_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY coordinator_id (coordinator_id),
        KEY class_id (class_id),
        KEY student_id (student_id)
    ) {$charset};");
}
add_action('init', 'mrun_create_school_tables');

// -------------------------------------------------------
// SCHOOL REST ENDPOINTS
// -------------------------------------------------------
add_action('rest_api_init', function() {
    $auth = function() { return is_user_logged_in(); };

    register_rest_route('20mrun/v1', '/school/classes', [
        ['methods' => 'GET',  'callback' => 'mrun_get_classes',    'permission_callback' => $auth],
        ['methods' => 'POST', 'callback' => 'mrun_create_class',   'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/school/classes/(?P<id>\d+)', [
        ['methods' => 'DELETE', 'callback' => 'mrun_delete_class', 'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/school/students', [
        ['methods' => 'GET',  'callback' => 'mrun_get_students',   'permission_callback' => $auth],
        ['methods' => 'POST', 'callback' => 'mrun_create_student', 'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/school/students/(?P<id>\d+)', [
        ['methods' => 'DELETE', 'callback' => 'mrun_delete_student', 'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/school/submit-entry', [
        'methods' => 'POST', 'callback' => 'mrun_school_submit_entry', 'permission_callback' => $auth,
    ]);
    register_rest_route('20mrun/v1', '/school/history', [
        'methods' => 'GET', 'callback' => 'mrun_school_history_data', 'permission_callback' => $auth,
    ]);
    register_rest_route('20mrun/v1', '/school/leaderboard', [
        'methods' => 'GET', 'callback' => 'mrun_school_leaderboard_data', 'permission_callback' => '__return_true',
    ]);
    register_rest_route('20mrun/v1', '/school/stats', [
        'methods' => 'GET', 'callback' => 'mrun_school_stats', 'permission_callback' => $auth,
    ]);
});

function mrun_get_classes(WP_REST_Request $req) {
    global $wpdb;
    $uid  = get_current_user_id();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT c.*, COUNT(s.id) as student_count
         FROM {$wpdb->prefix}mrun_classes c
         LEFT JOIN {$wpdb->prefix}mrun_students s ON s.class_id = c.id
         WHERE c.coordinator_id = %d GROUP BY c.id ORDER BY c.name ASC", $uid
    ), ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_create_class(WP_REST_Request $req) {
    global $wpdb;
    $name = sanitize_text_field($req->get_param('name'));
    if (!$name) return new WP_Error('missing', 'Class name required.', ['status' => 400]);
    $wpdb->insert($wpdb->prefix . 'mrun_classes', [
        'coordinator_id' => get_current_user_id(),
        'name'           => $name,
        'created_at'     => current_time('mysql'),
    ]);
    return rest_ensure_response(['success' => true, 'id' => $wpdb->insert_id, 'name' => $name, 'student_count' => 0, 'created_at' => current_time('mysql')]);
}

function mrun_delete_class(WP_REST_Request $req) {
    global $wpdb;
    $id  = intval($req->get_param('id'));
    $uid = get_current_user_id();
    $ok  = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}mrun_classes WHERE id=%d AND coordinator_id=%d", $id, $uid));
    if (!$ok) return new WP_Error('not_found', 'Class not found.', ['status' => 404]);
    $wpdb->delete($wpdb->prefix . 'mrun_students',      ['class_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'mrun_school_entries', ['class_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'mrun_classes',       ['id' => $id]);
    return rest_ensure_response(['success' => true]);
}

function mrun_get_students(WP_REST_Request $req) {
    global $wpdb;
    $uid      = get_current_user_id();
    $class_id = intval($req->get_param('class_id'));
    $where    = $class_id ? $wpdb->prepare("AND s.class_id = %d", $class_id) : '';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT s.*, c.name as class_name
         FROM {$wpdb->prefix}mrun_students s
         LEFT JOIN {$wpdb->prefix}mrun_classes c ON c.id = s.class_id
         WHERE s.coordinator_id = %d {$where}
         ORDER BY c.name ASC, s.name ASC", $uid
    ), ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_create_student(WP_REST_Request $req) {
    global $wpdb;
    $uid      = get_current_user_id();
    $name     = sanitize_text_field($req->get_param('name'));
    $class_id = intval($req->get_param('class_id'));
    if (!$name || !$class_id) return new WP_Error('missing', 'Name and class required.', ['status' => 400]);
    $class = $wpdb->get_row($wpdb->prepare(
        "SELECT id, name FROM {$wpdb->prefix}mrun_classes WHERE id=%d AND coordinator_id=%d", $class_id, $uid
    ));
    if (!$class) return new WP_Error('not_found', 'Class not found.', ['status' => 404]);
    $wpdb->insert($wpdb->prefix . 'mrun_students', [
        'class_id' => $class_id, 'coordinator_id' => $uid,
        'name' => $name, 'created_at' => current_time('mysql'),
    ]);
    return rest_ensure_response(['success' => true, 'id' => $wpdb->insert_id, 'name' => $name, 'class_id' => $class_id, 'class_name' => $class->name, 'created_at' => current_time('mysql')]);
}

function mrun_delete_student(WP_REST_Request $req) {
    global $wpdb;
    $id  = intval($req->get_param('id'));
    $uid = get_current_user_id();
    $ok  = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}mrun_students WHERE id=%d AND coordinator_id=%d", $id, $uid));
    if (!$ok) return new WP_Error('not_found', 'Student not found.', ['status' => 404]);
    $wpdb->delete($wpdb->prefix . 'mrun_school_entries', ['student_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'mrun_students',       ['id' => $id]);
    return rest_ensure_response(['success' => true]);
}

function mrun_school_submit_entry(WP_REST_Request $req) {
    global $wpdb;
    $uid        = get_current_user_id();
    $student_id = intval($req->get_param('student_id'));
    $datetime   = sanitize_text_field($req->get_param('datetime'));
    $laps       = intval($req->get_param('laps'));
    $observer   = sanitize_text_field($req->get_param('observer'));
    $notes      = sanitize_text_field($req->get_param('notes'));
    if (!$student_id || !$datetime || !$laps || !$observer)
        return new WP_Error('missing', 'Required fields missing.', ['status' => 400]);
    if ($laps < 1 || $laps > 100)
        return new WP_Error('invalid', 'Laps must be 1–100.', ['status' => 400]);
    $student = $wpdb->get_row($wpdb->prepare(
        "SELECT s.*, c.name as class_name FROM {$wpdb->prefix}mrun_students s
         LEFT JOIN {$wpdb->prefix}mrun_classes c ON c.id = s.class_id
         WHERE s.id = %d AND s.coordinator_id = %d", $student_id, $uid
    ));
    if (!$student) return new WP_Error('not_found', 'Student not found.', ['status' => 404]);
    $wpdb->insert($wpdb->prefix . 'mrun_school_entries', [
        'coordinator_id' => $uid, 'class_id' => $student->class_id,
        'student_id' => $student_id, 'student_name' => $student->name,
        'class_name' => $student->class_name, 'datetime' => $datetime,
        'laps' => $laps, 'observer' => $observer, 'notes' => $notes,
        'created_at' => current_time('mysql'),
    ]);
    do_action('litespeed_purge_url', home_url('/school-dashboard/'));
    return rest_ensure_response(['success' => true, 'id' => $wpdb->insert_id]);
}

function mrun_school_history_data(WP_REST_Request $req) {
    global $wpdb;
    $uid      = get_current_user_id();
    $class_id = intval($req->get_param('class_id'));
    $where    = $class_id ? $wpdb->prepare("AND class_id = %d", $class_id) : '';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mrun_school_entries WHERE coordinator_id = %d {$where} ORDER BY created_at DESC", $uid
    ), ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_school_leaderboard_data(WP_REST_Request $req) {
    global $wpdb;
    $coordinator_id = intval($req->get_param('coordinator_id'));
    $class_id       = intval($req->get_param('class_id'));
    $where = ''; $args = [];
    if ($coordinator_id) { $where .= ' AND coordinator_id = %d'; $args[] = $coordinator_id; }
    if ($class_id)       { $where .= ' AND class_id = %d';       $args[] = $class_id; }
    $sql = "SELECT student_id, student_name, class_name,
                   SUM(laps) as total_laps, COUNT(*) as entries,
                   MAX(created_at) as last_entry, ROUND(AVG(laps),1) as avg_laps
            FROM {$wpdb->prefix}mrun_school_entries WHERE 1=1 {$where}
            GROUP BY student_id, student_name, class_name ORDER BY total_laps DESC";
    $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_school_stats(WP_REST_Request $req) {
    global $wpdb;
    $uid = get_current_user_id();
    return rest_ensure_response([
        'classes'  => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mrun_classes WHERE coordinator_id=%d", $uid)),
        'students' => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mrun_students WHERE coordinator_id=%d", $uid)),
        'entries'  => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mrun_school_entries WHERE coordinator_id=%d", $uid)),
        'laps'     => (int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(laps),0) FROM {$wpdb->prefix}mrun_school_entries WHERE coordinator_id=%d", $uid)),
    ]);
}

// -------------------------------------------------------
// SCHOOL DASHBOARD SHORTCODE (tabbed)
// -------------------------------------------------------
add_shortcode('mrun_school_dashboard', function() {
    if (!is_user_logged_in()) { wp_safe_redirect(home_url('/log-in/')); exit; }
    $user       = wp_get_current_user();
    $first_name = $user->first_name ?: $user->display_name;
    $uid        = get_current_user_id();
    ob_start(); ?>
<style>
.sc-wrap{max-width:1000px;margin:0 auto;padding:20px 20px 60px;font-family:inherit}
.sc-hero{background:linear-gradient(135deg,#1a1a2e,#16213e,#0f3460);border-radius:16px;padding:28px 36px;margin-bottom:22px;color:#fff;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
.sc-hero h1{font-size:1.45rem;font-weight:700;margin:0 0 4px}.sc-hero p{margin:0;opacity:.7;font-size:.88rem}
.sc-hero-badge{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.2);border-radius:50px;padding:6px 16px;font-size:.8rem;font-weight:500;white-space:nowrap}
.sc-tabs{display:flex;background:#fff;border-radius:12px;border:1px solid #eee;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.06);margin-bottom:24px;flex-wrap:wrap}
.sc-tab{flex:1;padding:13px 10px;text-align:center;font-size:.82rem;font-weight:500;color:#888;cursor:pointer;border:none;background:none;border-bottom:3px solid transparent;transition:all .15s;white-space:nowrap;min-width:80px}
.sc-tab:hover{color:#4f46e5;background:#f9f8ff}.sc-tab.active{color:#4f46e5;border-bottom-color:#4f46e5;background:#f5f3ff}
.sc-tab-icon{display:block;font-size:1.1rem;margin-bottom:2px}
.sc-panel{display:none}.sc-panel.active{display:block}
.sc-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-bottom:22px}
.sc-stat{background:#fff;border-radius:12px;padding:18px 16px;box-shadow:0 2px 12px rgba(0,0,0,.07);text-align:center;border-top:3px solid #4f46e5}
.sc-stat-n{font-size:1.7rem;font-weight:700;color:#1a1a2e}.sc-stat-l{font-size:.72rem;color:#888;text-transform:uppercase;letter-spacing:.05em;margin-top:4px}
.sc-action-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:22px}
.sc-action-card{background:#fff;border-radius:12px;border:1px solid #eee;padding:18px 16px;box-shadow:0 2px 10px rgba(0,0,0,.05);cursor:pointer;transition:transform .15s,box-shadow .15s;text-align:center}
.sc-action-card:hover{transform:translateY(-2px);box-shadow:0 6px 20px rgba(0,0,0,.1)}
.sc-action-card-icon{font-size:1.8rem;margin-bottom:8px}.sc-action-card-title{font-size:.9rem;font-weight:600;color:#1a1a2e;margin:0 0 4px}.sc-action-card-desc{font-size:.78rem;color:#999;margin:0}
.sc-box{background:#fff;border-radius:12px;border:1px solid #eee;box-shadow:0 2px 10px rgba(0,0,0,.05);margin-bottom:20px;overflow:hidden}
.sc-box-head{padding:14px 18px;border-bottom:1px solid #f0f0f0;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px}
.sc-box-head-title{font-size:.9rem;font-weight:600;color:#1a1a2e}
.sc-add-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.sc-add-row input,.sc-add-row select{padding:7px 11px;border:1px solid #ddd;border-radius:7px;font-size:.83rem;min-width:130px;background:#fff}
.sc-add-row input:focus,.sc-add-row select:focus{outline:none;border-color:#4f46e5}
.sc-add-row button{padding:7px 14px;background:#4f46e5;color:#fff;border:none;border-radius:7px;font-size:.83rem;cursor:pointer;white-space:nowrap}
.sc-add-row button:hover{background:#3730a3}
.sc-table-wrap{overflow-x:auto}
.sc-table{width:100%;border-collapse:collapse}
.sc-table thead th{padding:10px 16px;text-align:left;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:#aaa;background:#fafafa;border-bottom:1px solid #f0f0f0}
.sc-table tbody td{padding:11px 16px;font-size:.86rem;border-bottom:1px solid #f7f7f7;color:#444}
.sc-table tbody tr:last-child td{border-bottom:none}.sc-table tbody tr:hover td{background:#fafafa}
.sc-del{background:none;border:none;color:#e53e3e;cursor:pointer;font-size:.78rem;padding:3px 8px;border-radius:5px}
.sc-del:hover{background:#fff5f5}
.sc-class-badge{background:#ede9fe;color:#5b21b6;font-size:.72rem;padding:2px 8px;border-radius:20px;font-weight:500}
.sc-laps-pill{display:inline-block;background:linear-gradient(90deg,#4f46e5,#7c3aed);color:#fff;font-weight:600;padding:2px 9px;border-radius:20px;font-size:.78rem}
.sc-rank{display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:50%;font-weight:700;font-size:.85rem}
.sc-r1{background:linear-gradient(135deg,#FFD700,#FFA500);color:#fff}.sc-r2{background:linear-gradient(135deg,#C0C0C0,#A0A0A0);color:#fff}.sc-r3{background:linear-gradient(135deg,#CD7F32,#A0522D);color:#fff}.sc-ro{background:#f0f0f0;color:#555}
.sc-filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding:12px 16px;border-bottom:1px solid #f0f0f0;background:#fafafa}
.sc-filters select{padding:7px 11px;border:1px solid #ddd;border-radius:7px;font-size:.83rem;background:#fff}
.sc-msg{padding:8px 16px;font-size:.82rem;display:none}
.sc-msg.ok{background:#f0fff4;color:#276749;border-bottom:1px solid #9ae6b4}.sc-msg.err{background:#fff5f5;color:#c53030;border-bottom:1px solid #fc8181}
.sc-empty,.sc-loading{text-align:center;padding:36px;color:#bbb;font-size:.88rem}
.sc-form-wrap{max-width:520px;margin:0 auto}
.sc-form-card{background:#fff;border-radius:14px;border:1px solid #e5e5e5;padding:28px 30px;box-shadow:0 2px 16px rgba(0,0,0,.07)}
.sc-form-title{font-size:1.05rem;font-weight:700;color:#1a1a2e;margin:0 0 20px}
.sc-fg{margin-bottom:15px}.sc-fl{display:block;font-size:11px;font-weight:600;color:#666;margin-bottom:5px;text-transform:uppercase;letter-spacing:.05em}
.sc-fi,.sc-fsel{width:100%;padding:9px 12px;border:1px solid #ddd;border-radius:8px;font-size:14px;background:#fff;color:#222;box-sizing:border-box}
.sc-fi:focus,.sc-fsel:focus{outline:none;border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.12)}
.sc-frow{display:flex;gap:12px}.sc-frow .sc-fg{flex:1}
.sc-submit-btn{width:100%;padding:11px;background:#4f46e5;color:#fff;font-size:14px;font-weight:500;border:none;border-radius:8px;cursor:pointer;margin-top:4px}
.sc-submit-btn:disabled{opacity:.5;cursor:not-allowed}.sc-submit-btn:hover:not(:disabled){background:#3730a3}
.sc-form-ok{margin-top:12px;padding:10px 14px;border-radius:8px;font-size:13px;text-align:center;background:#f0fff4;color:#276749;border:1px solid #9ae6b4;display:none}
.sc-form-er{margin-top:12px;padding:10px 14px;border-radius:8px;font-size:13px;text-align:center;background:#fff5f5;color:#c53030;border:1px solid #fc8181;display:none}
.sc-req{color:#e53e3e}.sc-opt{color:#aaa;font-weight:400;font-size:11px;margin-left:4px;text-transform:none}
.sc-laps-n{font-weight:700;color:#4f46e5}
@media(max-width:600px){.sc-hero{padding:20px 18px}.sc-hero h1{font-size:1.2rem}.sc-tab{font-size:.75rem;padding:11px 6px}}
</style>

<div class="sc-wrap">
  <div class="sc-hero">
    <div><h1>Welcome, <?php echo esc_html($first_name); ?>! &#x1F393;</h1><p>Manage classes, enter results and view rankings.</p></div>
    <div class="sc-hero-badge">&#x1F3EB; School Coordinator</div>
  </div>

  <div class="sc-tabs">
    <button class="sc-tab active" onclick="scTab('dashboard')"><span class="sc-tab-icon">&#x1F4CA;</span>Dashboard</button>
    <button class="sc-tab" onclick="scTab('log')"><span class="sc-tab-icon">&#x1F4DD;</span>Log Entry</button>
    <button class="sc-tab" onclick="scTab('classes')"><span class="sc-tab-icon">&#x1F4DA;</span>Classes</button>
    <button class="sc-tab" onclick="scTab('students')"><span class="sc-tab-icon">&#x1F9D1;&#x200D;&#x1F393;</span>Students</button>
    <button class="sc-tab" onclick="scTab('history')"><span class="sc-tab-icon">&#x1F4CB;</span>History</button>
    <button class="sc-tab" onclick="scTab('leaderboard')"><span class="sc-tab-icon">&#x1F3C6;</span>Leaderboard</button>
  </div>

  <!-- DASHBOARD -->
  <div class="sc-panel active" id="sc-panel-dashboard">
    <div class="sc-stats">
      <div class="sc-stat"><div class="sc-stat-n" id="sc-st-classes">&mdash;</div><div class="sc-stat-l">Classes</div></div>
      <div class="sc-stat"><div class="sc-stat-n" id="sc-st-students">&mdash;</div><div class="sc-stat-l">Students</div></div>
      <div class="sc-stat"><div class="sc-stat-n" id="sc-st-entries">&mdash;</div><div class="sc-stat-l">Total Entries</div></div>
      <div class="sc-stat"><div class="sc-stat-n" id="sc-st-laps">&mdash;</div><div class="sc-stat-l">Total Laps</div></div>
    </div>
    <div class="sc-action-cards">
      <div class="sc-action-card" onclick="scTab('log')"><div class="sc-action-card-icon">&#x1F4DD;</div><p class="sc-action-card-title">Enter Class Result</p><p class="sc-action-card-desc">Record laps for a student</p></div>
      <div class="sc-action-card" onclick="scTab('classes')"><div class="sc-action-card-icon">&#x1F4DA;</div><p class="sc-action-card-title">Manage Classes</p><p class="sc-action-card-desc">Add or remove classes</p></div>
      <div class="sc-action-card" onclick="scTab('students')"><div class="sc-action-card-icon">&#x1F9D1;&#x200D;&#x1F393;</div><p class="sc-action-card-title">Manage Students</p><p class="sc-action-card-desc">Add or remove students</p></div>
      <div class="sc-action-card" onclick="scTab('leaderboard')"><div class="sc-action-card-icon">&#x1F3C6;</div><p class="sc-action-card-title">Leaderboard</p><p class="sc-action-card-desc">Top students by total laps</p></div>
    </div>
    <div class="sc-box">
      <div class="sc-box-head"><span class="sc-box-head-title">&#x1F550; Recent Entries</span><button style="background:none;border:none;color:#4f46e5;font-size:.82rem;cursor:pointer" onclick="scTab('history')">View all &rarr;</button></div>
      <div class="sc-table-wrap"><table class="sc-table"><thead><tr><th>Student</th><th>Class</th><th>Date</th><th>Laps</th><th>Observer</th></tr></thead><tbody id="sc-recent-body"><tr><td colspan="5" class="sc-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- LOG ENTRY -->
  <div class="sc-panel" id="sc-panel-log">
    <div class="sc-form-wrap"><div class="sc-form-card">
      <p class="sc-form-title">&#x1F4DD; Log Student Run Entry</p>
      <div class="sc-fg"><label class="sc-fl">Class <span class="sc-req">*</span></label><select class="sc-fsel" id="sc-log-class" onchange="scFilterLogStudents()"><option value="">Select class...</option></select></div>
      <div class="sc-fg"><label class="sc-fl">Student <span class="sc-req">*</span></label><select class="sc-fsel" id="sc-log-student"><option value="">Select student...</option></select></div>
      <div class="sc-frow">
        <div class="sc-fg"><label class="sc-fl">Date <span class="sc-req">*</span></label><input class="sc-fi" type="date" id="sc-log-date"></div>
        <div class="sc-fg"><label class="sc-fl">Time <span class="sc-req">*</span></label><input class="sc-fi" type="time" id="sc-log-time"></div>
      </div>
      <div class="sc-fg"><label class="sc-fl">No. of Laps <span class="sc-req">*</span></label><input class="sc-fi" type="number" id="sc-log-laps" min="1" max="100" placeholder="Laps completed"></div>
      <div class="sc-fg"><label class="sc-fl">Observed By <span class="sc-req">*</span></label><input class="sc-fi" type="text" id="sc-log-obs" placeholder="Observer name"></div>
      <div class="sc-fg"><label class="sc-fl">Notes <span class="sc-opt">(optional)</span></label><input class="sc-fi" type="text" id="sc-log-notes" placeholder="Any notes..."></div>
      <button class="sc-submit-btn" id="sc-log-btn" onclick="scSubmitEntry()">Submit Entry</button>
      <div class="sc-form-ok" id="sc-log-ok">&#10003; Run logged successfully!</div>
      <div class="sc-form-er" id="sc-log-er"></div>
    </div></div>
  </div>

  <!-- CLASSES -->
  <div class="sc-panel" id="sc-panel-classes">
    <div class="sc-box">
      <div class="sc-box-head">
        <span class="sc-box-head-title">&#x1F4DA; Classes</span>
        <div class="sc-add-row"><input type="text" id="sc-new-class" placeholder="Class name (e.g. Year 7A)" onkeydown="if(event.key==='Enter')scAddClass()"><button onclick="scAddClass()">+ Add Class</button></div>
      </div>
      <div class="sc-msg" id="sc-class-msg"></div>
      <div class="sc-table-wrap"><table class="sc-table"><thead><tr><th>Class Name</th><th>Students</th><th>Created</th><th></th></tr></thead><tbody id="sc-class-body"><tr><td colspan="4" class="sc-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- STUDENTS -->
  <div class="sc-panel" id="sc-panel-students">
    <div class="sc-box">
      <div class="sc-box-head">
        <span class="sc-box-head-title">&#x1F9D1;&#x200D;&#x1F393; Students</span>
        <div class="sc-add-row"><select id="sc-stu-class-sel"><option value="">Select class...</option></select><input type="text" id="sc-new-student" placeholder="Student name" onkeydown="if(event.key==='Enter')scAddStudent()"><button onclick="scAddStudent()">+ Add Student</button></div>
      </div>
      <div class="sc-msg" id="sc-student-msg"></div>
      <div class="sc-filters"><select id="sc-stu-filter" onchange="scRenderStudents()"><option value="">All Classes</option></select></div>
      <div class="sc-table-wrap"><table class="sc-table"><thead><tr><th>Student Name</th><th>Class</th><th>Created</th><th></th></tr></thead><tbody id="sc-student-body"><tr><td colspan="4" class="sc-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- HISTORY -->
  <div class="sc-panel" id="sc-panel-history">
    <div class="sc-box">
      <div class="sc-box-head"><span class="sc-box-head-title">&#x1F4CB; Run History</span></div>
      <div class="sc-filters"><select id="sc-hist-filter" onchange="scLoadHistory()"><option value="">All Classes</option></select></div>
      <div class="sc-table-wrap"><table class="sc-table"><thead><tr><th>#</th><th>Student</th><th>Class</th><th>Date/Time</th><th>Laps</th><th>Observer</th><th>Notes</th></tr></thead><tbody id="sc-history-body"><tr><td colspan="7" class="sc-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- LEADERBOARD -->
  <div class="sc-panel" id="sc-panel-leaderboard">
    <div class="sc-box">
      <div class="sc-box-head"><span class="sc-box-head-title">&#x1F3C6; Class Leaderboard</span></div>
      <div class="sc-filters"><select id="sc-lb-filter" onchange="scLoadLeaderboard()"><option value="">All Classes</option></select></div>
      <div class="sc-table-wrap"><table class="sc-table"><thead><tr><th style="width:50px">Rank</th><th>Student</th><th>Class</th><th>Total Laps</th><th>Avg Laps</th><th>Entries</th><th>Last Entry</th></tr></thead><tbody id="sc-lb-body"><tr><td colspan="7" class="sc-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
      <div style="text-align:right;font-size:.72rem;color:#aaa;padding:10px 16px" id="sc-lb-updated"></div>
    </div>
  </div>
</div>

<script>
(function(){
  var nc=(typeof MRUN_NONCE!=='undefined')?MRUN_NONCE:'';
  var CID=<?php echo intval($uid); ?>;
  var allClasses=[], allStudents=[];

  function esc(s){if(!s)return'';return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
  function fmt(d){return d?d.split(' ')[0]:'';}
  function api(url,opts){return fetch('/wp-json/20mrun/v1'+url,Object.assign({credentials:'include',headers:{'Content-Type':'application/json','X-WP-Nonce':nc}},opts||{}));}
  function showMsg(id,text,type){var el=document.getElementById(id);el.textContent=text;el.className='sc-msg '+type;el.style.display='block';setTimeout(function(){el.style.display='none';},3500);}

  window.scTab=function(name){
    document.querySelectorAll('.sc-tab').forEach(function(t){t.classList.remove('active');});
    document.querySelectorAll('.sc-panel').forEach(function(p){p.classList.remove('active');});
    var map={dashboard:0,log:1,classes:2,students:3,history:4,leaderboard:5};
    var tabs=document.querySelectorAll('.sc-tab');
    if(tabs[map[name]]) tabs[map[name]].classList.add('active');
    var panel=document.getElementById('sc-panel-'+name);
    if(panel) panel.classList.add('active');
    if(name==='history') scLoadHistory();
    if(name==='leaderboard') scLoadLeaderboard();
  };

  function loadStats(){api('/school/stats').then(function(r){return r.json();}).then(function(d){document.getElementById('sc-st-classes').textContent=d.classes||0;document.getElementById('sc-st-students').textContent=d.students||0;document.getElementById('sc-st-entries').textContent=d.entries||0;document.getElementById('sc-st-laps').textContent=(d.laps||0).toLocaleString();}).catch(function(){});}

  function loadClasses(){
    api('/school/classes').then(function(r){return r.json();}).then(function(data){
      allClasses=Array.isArray(data)?data:[];
      renderClasses();syncClassDropdowns();
    }).catch(function(){});
  }

  function renderClasses(){
    var tbody=document.getElementById('sc-class-body');
    if(!allClasses.length){tbody.innerHTML='<tr><td colspan="4" class="sc-empty">No classes yet. Add one above.</td></tr>';return;}
    tbody.innerHTML=allClasses.map(function(c){return '<tr><td><strong>'+esc(c.name)+'</strong></td><td>'+c.student_count+'</td><td>'+fmt(c.created_at)+'</td><td><button class="sc-del" onclick="scDeleteClass('+c.id+',\''+esc(c.name)+'\')">&#x1F5D1; Delete</button></td></tr>';}).join('');
  }

  function syncClassDropdowns(){
    ['sc-stu-class-sel','sc-log-class','sc-stu-filter','sc-hist-filter','sc-lb-filter'].forEach(function(id){
      var sel=document.getElementById(id);if(!sel)return;
      var prev=sel.value;var isFilter=(id==='sc-stu-filter'||id==='sc-hist-filter'||id==='sc-lb-filter');
      sel.innerHTML=isFilter?'<option value="">All Classes</option>':'<option value="">Select class...</option>';
      allClasses.forEach(function(c){var o=document.createElement('option');o.value=c.id;o.textContent=c.name;sel.appendChild(o);});
      if(prev) sel.value=prev;
    });
  }

  window.scAddClass=function(){
    var name=document.getElementById('sc-new-class').value.trim();
    if(!name){showMsg('sc-class-msg','Please enter a class name.','err');return;}
    api('/school/classes',{method:'POST',body:JSON.stringify({name:name})}).then(function(r){return r.json();}).then(function(d){
      if(d.success){document.getElementById('sc-new-class').value='';allClasses.push({id:d.id,name:d.name,student_count:0,created_at:d.created_at||''});allClasses.sort(function(a,b){return a.name.localeCompare(b.name);});renderClasses();syncClassDropdowns();loadStats();showMsg('sc-class-msg','Class "'+name+'" added.','ok');}
      else showMsg('sc-class-msg',d.message||'Error.','err');
    }).catch(function(){showMsg('sc-class-msg','Network error.','err');});
  };

  window.scDeleteClass=function(id,name){
    if(!confirm('Delete class "'+name+'" and all its students and entries?')) return;
    api('/school/classes/'+id,{method:'DELETE'}).then(function(r){return r.json();}).then(function(d){
      if(d.success){allClasses=allClasses.filter(function(c){return c.id!=id;});allStudents=allStudents.filter(function(s){return s.class_id!=id;});renderClasses();renderStudents();syncClassDropdowns();loadStats();loadRecent();}
    }).catch(function(){});
  };

  function loadStudents(){
    api('/school/students').then(function(r){return r.json();}).then(function(data){
      allStudents=Array.isArray(data)?data:[];renderStudents();syncStudentDropdown();
    }).catch(function(){});
  }

  function renderStudents(){
    var filter=document.getElementById('sc-stu-filter')?document.getElementById('sc-stu-filter').value:'';
    var list=filter?allStudents.filter(function(s){return s.class_id==filter;}):allStudents;
    var tbody=document.getElementById('sc-student-body');
    if(!list.length){tbody.innerHTML='<tr><td colspan="4" class="sc-empty">No students yet. Add one above.</td></tr>';return;}
    tbody.innerHTML=list.map(function(s){return '<tr><td>'+esc(s.name)+'</td><td><span class="sc-class-badge">'+esc(s.class_name)+'</span></td><td>'+fmt(s.created_at)+'</td><td><button class="sc-del" onclick="scDeleteStudent('+s.id+',\''+esc(s.name)+'\')">&#x1F5D1; Delete</button></td></tr>';}).join('');
  }
  window.scRenderStudents=renderStudents;

  function syncStudentDropdown(){
    var sel=document.getElementById('sc-log-student');if(!sel)return;
    var prev=sel.value;sel.innerHTML='<option value="">Select student...</option>';
    var classFilter=document.getElementById('sc-log-class')?document.getElementById('sc-log-class').value:'';
    var list=classFilter?allStudents.filter(function(s){return s.class_id==classFilter;}):allStudents;
    list.forEach(function(s){var o=document.createElement('option');o.value=s.id;o.textContent=s.name;sel.appendChild(o);});
    if(prev) sel.value=prev;
  }
  window.scFilterLogStudents=function(){syncStudentDropdown();};

  window.scAddStudent=function(){
    var name=document.getElementById('sc-new-student').value.trim();
    var cid=parseInt(document.getElementById('sc-stu-class-sel').value)||0;
    if(!name||!cid){showMsg('sc-student-msg','Please select a class and enter a student name.','err');return;}
    api('/school/students',{method:'POST',body:JSON.stringify({name:name,class_id:cid})}).then(function(r){return r.json();}).then(function(d){
      if(d.success){document.getElementById('sc-new-student').value='';allStudents.push({id:d.id,name:d.name,class_id:d.class_id,class_name:d.class_name,created_at:d.created_at||''});allStudents.sort(function(a,b){return a.class_name.localeCompare(b.class_name)||a.name.localeCompare(b.name);});renderStudents();syncStudentDropdown();var cls=allClasses.find(function(c){return c.id==cid;});if(cls)cls.student_count=(parseInt(cls.student_count)||0)+1;renderClasses();loadStats();showMsg('sc-student-msg','Student "'+name+'" added.','ok');}
      else showMsg('sc-student-msg',d.message||'Error.','err');
    }).catch(function(){showMsg('sc-student-msg','Network error.','err');});
  };

  window.scDeleteStudent=function(id,name){
    if(!confirm('Delete student "'+name+'" and all their entries?')) return;
    api('/school/students/'+id,{method:'DELETE'}).then(function(r){return r.json();}).then(function(d){
      if(d.success){var s=allStudents.find(function(x){return x.id==id;});allStudents=allStudents.filter(function(x){return x.id!=id;});if(s){var cls=allClasses.find(function(c){return c.id==s.class_id;});if(cls)cls.student_count=Math.max(0,(parseInt(cls.student_count)||0)-1);renderClasses();}renderStudents();syncStudentDropdown();loadStats();loadRecent();}
    }).catch(function(){});
  };

  (function initDatetime(){
    var p=function(n){return String(n).padStart(2,'0');};
    function today(){var n=new Date();return n.getFullYear()+'-'+p(n.getMonth()+1)+'-'+p(n.getDate());}
    function nowt(){var n=new Date();return p(n.getHours())+':'+p(n.getMinutes());}
    var de=document.getElementById('sc-log-date'),te=document.getElementById('sc-log-time');
    if(!de||!te)return;de.value=today();de.max=today();te.value=nowt();te.max=nowt();
    de.addEventListener('change',function(){if(de.value===today()){te.max=nowt();if(te.value>nowt())te.value=nowt();}else te.max='';});
  })();

  window.scSubmitEntry=function(){
    var ok=document.getElementById('sc-log-ok'),er=document.getElementById('sc-log-er');
    ok.style.display='none';er.style.display='none';
    var sid=parseInt(document.getElementById('sc-log-student').value)||0;
    var de=document.getElementById('sc-log-date'),te=document.getElementById('sc-log-time');
    var lv=parseInt(document.getElementById('sc-log-laps').value)||0;
    var ov=document.getElementById('sc-log-obs').value.trim();
    var nv=document.getElementById('sc-log-notes').value.trim();
    function showErr(m){er.textContent=m;er.style.display='block';}
    if(!sid){showErr('Please select a student.');return;}
    if(!de.value){showErr('Please select a date.');return;}
    if(!te.value){showErr('Please enter a time.');return;}
    if(new Date(de.value+'T'+te.value)>new Date()){showErr('Cannot log a future time.');return;}
    if(!lv||lv<1){showErr('Please enter valid laps.');return;}
    if(!ov){showErr('Please enter an observer name.');return;}
    if(!nc){showErr('Session error — please refresh.');return;}
    var pp=de.value.split('-');var dt=pp[2]+'/'+pp[1]+'/'+pp[0]+' '+te.value;
    var btn=document.getElementById('sc-log-btn');btn.disabled=true;btn.textContent='Submitting...';
    api('/school/submit-entry',{method:'POST',body:JSON.stringify({student_id:sid,datetime:dt,laps:lv,observer:ov,notes:nv})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.success){ok.style.display='block';document.getElementById('sc-log-student').value='';document.getElementById('sc-log-laps').value='';document.getElementById('sc-log-obs').value='';document.getElementById('sc-log-notes').value='';loadStats();loadRecent();}
      else showErr(d.message||'Submission failed.');
    }).catch(function(e){showErr('Network error: '+e.message);}).finally(function(){btn.disabled=false;btn.textContent='Submit Entry';});
  };

  function loadRecent(){
    api('/school/history').then(function(r){return r.json();}).then(function(data){
      data=Array.isArray(data)?data:[];var tbody=document.getElementById('sc-recent-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="5" class="sc-empty">No entries yet.</td></tr>';return;}
      tbody.innerHTML=data.slice(0,10).map(function(e){return '<tr><td>'+esc(e.student_name)+'</td><td><span class="sc-class-badge">'+esc(e.class_name)+'</span></td><td>'+fmt(e.created_at)+'</td><td><span class="sc-laps-pill">'+e.laps+' laps</span></td><td>'+esc(e.observer)+'</td></tr>';}).join('');
    }).catch(function(){});
  }

  window.scLoadHistory=function(){
    var cf=document.getElementById('sc-hist-filter').value;
    api('/school/history'+(cf?'?class_id='+cf:'')).then(function(r){return r.json();}).then(function(data){
      data=Array.isArray(data)?data:[];var tbody=document.getElementById('sc-history-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="7" class="sc-empty">No entries yet.</td></tr>';return;}
      tbody.innerHTML=data.map(function(e,i){return '<tr><td style="color:#aaa;font-size:.8rem">'+(i+1)+'</td><td>'+esc(e.student_name)+'</td><td><span class="sc-class-badge">'+esc(e.class_name)+'</span></td><td>'+esc(e.datetime)+'</td><td><span class="sc-laps-pill">'+e.laps+' laps</span></td><td>'+esc(e.observer)+'</td><td style="color:#888">'+(e.notes?esc(e.notes):'<span style="color:#ddd">&mdash;</span>')+'</td></tr>';}).join('');
    }).catch(function(){});
  };

  window.scLoadLeaderboard=function(){
    var cf=document.getElementById('sc-lb-filter').value;
    fetch('/wp-json/20mrun/v1/school/leaderboard?coordinator_id='+CID+(cf?'&class_id='+cf:''),{credentials:'same-origin'})
    .then(function(r){return r.json();}).then(function(data){
      data=Array.isArray(data)?data:[];var tbody=document.getElementById('sc-lb-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="7" class="sc-empty">No entries yet.</td></tr>';return;}
      tbody.innerHTML=data.map(function(r,i){var rank=i+1;var bc=rank===1?'sc-r1':rank===2?'sc-r2':rank===3?'sc-r3':'sc-ro';var medal=rank===1?'&#x1F947;':rank===2?'&#x1F948;':rank===3?'&#x1F949;':rank;var last=r.last_entry?r.last_entry.split(' ')[0]:'&mdash;';return '<tr><td><span class="sc-rank '+bc+'">'+medal+'</span></td><td>'+esc(r.student_name)+'</td><td><span class="sc-class-badge">'+esc(r.class_name)+'</span></td><td><span class="sc-laps-n">'+r.total_laps+'</span></td><td>'+r.avg_laps+'</td><td>'+r.entries+'</td><td>'+last+'</td></tr>';}).join('');
      document.getElementById('sc-lb-updated').textContent='Last updated: '+new Date().toLocaleString();
    }).catch(function(){});
  };

  loadStats();loadClasses();loadStudents();loadRecent();
})();
</script>
    <?php return ob_get_clean();
});

// -------------------------------------------------------
// COMMUNITY LEADER — DB TABLES
// -------------------------------------------------------
function mrun_create_community_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    dbDelta("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mrun_teams` (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        leader_id bigint(20) NOT NULL,
        name varchar(200) NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY leader_id (leader_id)
    ) {$charset};");

    dbDelta("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mrun_participants` (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        team_id bigint(20) NOT NULL,
        leader_id bigint(20) NOT NULL,
        name varchar(200) NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY team_id (team_id),
        KEY leader_id (leader_id)
    ) {$charset};");

    dbDelta("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mrun_community_entries` (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        leader_id bigint(20) NOT NULL,
        team_id bigint(20) NOT NULL,
        participant_id bigint(20) NOT NULL,
        participant_name varchar(200) NOT NULL,
        team_name varchar(200) NOT NULL,
        datetime varchar(50) NOT NULL,
        laps int(11) NOT NULL,
        observer varchar(200) NOT NULL,
        notes text,
        created_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY leader_id (leader_id),
        KEY team_id (team_id),
        KEY participant_id (participant_id)
    ) {$charset};");
}
add_action('init', 'mrun_create_community_tables');

// -------------------------------------------------------
// COMMUNITY REST ENDPOINTS
// -------------------------------------------------------
add_action('rest_api_init', function() {
    $auth = function() { return is_user_logged_in(); };

    register_rest_route('20mrun/v1', '/community/teams', [
        ['methods' => 'GET',  'callback' => 'mrun_get_teams',    'permission_callback' => $auth],
        ['methods' => 'POST', 'callback' => 'mrun_create_team',  'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/community/teams/(?P<id>\d+)', [
        ['methods' => 'DELETE', 'callback' => 'mrun_delete_team', 'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/community/participants', [
        ['methods' => 'GET',  'callback' => 'mrun_get_participants',   'permission_callback' => $auth],
        ['methods' => 'POST', 'callback' => 'mrun_create_participant', 'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/community/participants/(?P<id>\d+)', [
        ['methods' => 'DELETE', 'callback' => 'mrun_delete_participant', 'permission_callback' => $auth],
    ]);
    register_rest_route('20mrun/v1', '/community/submit-entry', [
        'methods' => 'POST', 'callback' => 'mrun_community_submit_entry', 'permission_callback' => $auth,
    ]);
    register_rest_route('20mrun/v1', '/community/history', [
        'methods' => 'GET', 'callback' => 'mrun_community_history_data', 'permission_callback' => $auth,
    ]);
    register_rest_route('20mrun/v1', '/community/leaderboard', [
        'methods' => 'GET', 'callback' => 'mrun_community_leaderboard_data', 'permission_callback' => '__return_true',
    ]);
    register_rest_route('20mrun/v1', '/community/stats', [
        'methods' => 'GET', 'callback' => 'mrun_community_stats', 'permission_callback' => $auth,
    ]);
});

function mrun_get_teams(WP_REST_Request $req) {
    global $wpdb;
    $uid  = get_current_user_id();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT t.*, COUNT(p.id) as participant_count
         FROM {$wpdb->prefix}mrun_teams t
         LEFT JOIN {$wpdb->prefix}mrun_participants p ON p.team_id = t.id
         WHERE t.leader_id = %d GROUP BY t.id ORDER BY t.name ASC", $uid
    ), ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_create_team(WP_REST_Request $req) {
    global $wpdb;
    $name = sanitize_text_field($req->get_param('name'));
    if (!$name) return new WP_Error('missing', 'Team name required.', ['status' => 400]);
    $wpdb->insert($wpdb->prefix . 'mrun_teams', [
        'leader_id' => get_current_user_id(), 'name' => $name, 'created_at' => current_time('mysql'),
    ]);
    return rest_ensure_response(['success' => true, 'id' => $wpdb->insert_id, 'name' => $name, 'participant_count' => 0, 'created_at' => current_time('mysql')]);
}

function mrun_delete_team(WP_REST_Request $req) {
    global $wpdb;
    $id  = intval($req->get_param('id'));
    $uid = get_current_user_id();
    $ok  = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}mrun_teams WHERE id=%d AND leader_id=%d", $id, $uid));
    if (!$ok) return new WP_Error('not_found', 'Team not found.', ['status' => 404]);
    $wpdb->delete($wpdb->prefix . 'mrun_participants',      ['team_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'mrun_community_entries', ['team_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'mrun_teams',            ['id' => $id]);
    return rest_ensure_response(['success' => true]);
}

function mrun_get_participants(WP_REST_Request $req) {
    global $wpdb;
    $uid     = get_current_user_id();
    $team_id = intval($req->get_param('team_id'));
    $where   = $team_id ? $wpdb->prepare("AND p.team_id = %d", $team_id) : '';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.*, t.name as team_name
         FROM {$wpdb->prefix}mrun_participants p
         LEFT JOIN {$wpdb->prefix}mrun_teams t ON t.id = p.team_id
         WHERE p.leader_id = %d {$where}
         ORDER BY t.name ASC, p.name ASC", $uid
    ), ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_create_participant(WP_REST_Request $req) {
    global $wpdb;
    $uid     = get_current_user_id();
    $name    = sanitize_text_field($req->get_param('name'));
    $team_id = intval($req->get_param('team_id'));
    if (!$name || !$team_id) return new WP_Error('missing', 'Name and team required.', ['status' => 400]);
    $team = $wpdb->get_row($wpdb->prepare(
        "SELECT id, name FROM {$wpdb->prefix}mrun_teams WHERE id=%d AND leader_id=%d", $team_id, $uid
    ));
    if (!$team) return new WP_Error('not_found', 'Team not found.', ['status' => 404]);
    $wpdb->insert($wpdb->prefix . 'mrun_participants', [
        'team_id' => $team_id, 'leader_id' => $uid, 'name' => $name, 'created_at' => current_time('mysql'),
    ]);
    return rest_ensure_response(['success' => true, 'id' => $wpdb->insert_id, 'name' => $name, 'team_id' => $team_id, 'team_name' => $team->name, 'created_at' => current_time('mysql')]);
}

function mrun_delete_participant(WP_REST_Request $req) {
    global $wpdb;
    $id  = intval($req->get_param('id'));
    $uid = get_current_user_id();
    $ok  = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}mrun_participants WHERE id=%d AND leader_id=%d", $id, $uid));
    if (!$ok) return new WP_Error('not_found', 'Participant not found.', ['status' => 404]);
    $wpdb->delete($wpdb->prefix . 'mrun_community_entries', ['participant_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'mrun_participants',      ['id' => $id]);
    return rest_ensure_response(['success' => true]);
}

function mrun_community_submit_entry(WP_REST_Request $req) {
    global $wpdb;
    $uid            = get_current_user_id();
    $participant_id = intval($req->get_param('participant_id'));
    $datetime       = sanitize_text_field($req->get_param('datetime'));
    $laps           = intval($req->get_param('laps'));
    $observer       = sanitize_text_field($req->get_param('observer'));
    $notes          = sanitize_text_field($req->get_param('notes'));
    if (!$participant_id || !$datetime || !$laps || !$observer)
        return new WP_Error('missing', 'Required fields missing.', ['status' => 400]);
    if ($laps < 1 || $laps > 100)
        return new WP_Error('invalid', 'Laps must be 1–100.', ['status' => 400]);
    $participant = $wpdb->get_row($wpdb->prepare(
        "SELECT p.*, t.name as team_name FROM {$wpdb->prefix}mrun_participants p
         LEFT JOIN {$wpdb->prefix}mrun_teams t ON t.id = p.team_id
         WHERE p.id = %d AND p.leader_id = %d", $participant_id, $uid
    ));
    if (!$participant) return new WP_Error('not_found', 'Participant not found.', ['status' => 404]);
    $wpdb->insert($wpdb->prefix . 'mrun_community_entries', [
        'leader_id' => $uid, 'team_id' => $participant->team_id,
        'participant_id' => $participant_id, 'participant_name' => $participant->name,
        'team_name' => $participant->team_name, 'datetime' => $datetime,
        'laps' => $laps, 'observer' => $observer, 'notes' => $notes,
        'created_at' => current_time('mysql'),
    ]);
    do_action('litespeed_purge_url', home_url('/community-dashboard/'));
    return rest_ensure_response(['success' => true, 'id' => $wpdb->insert_id]);
}

function mrun_community_history_data(WP_REST_Request $req) {
    global $wpdb;
    $uid     = get_current_user_id();
    $team_id = intval($req->get_param('team_id'));
    $where   = $team_id ? $wpdb->prepare("AND team_id = %d", $team_id) : '';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mrun_community_entries WHERE leader_id = %d {$where} ORDER BY created_at DESC", $uid
    ), ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_community_leaderboard_data(WP_REST_Request $req) {
    global $wpdb;
    $leader_id = intval($req->get_param('leader_id'));
    $team_id   = intval($req->get_param('team_id'));
    $where = ''; $args = [];
    if ($leader_id) { $where .= ' AND leader_id = %d'; $args[] = $leader_id; }
    if ($team_id)   { $where .= ' AND team_id = %d';   $args[] = $team_id; }
    $sql = "SELECT participant_id, participant_name, team_name,
                   SUM(laps) as total_laps, COUNT(*) as entries,
                   MAX(created_at) as last_entry, ROUND(AVG(laps),1) as avg_laps
            FROM {$wpdb->prefix}mrun_community_entries WHERE 1=1 {$where}
            GROUP BY participant_id, participant_name, team_name ORDER BY total_laps DESC";
    $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);
    return rest_ensure_response($rows ?: []);
}

function mrun_community_stats(WP_REST_Request $req) {
    global $wpdb;
    $uid = get_current_user_id();
    return rest_ensure_response([
        'teams'        => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mrun_teams WHERE leader_id=%d", $uid)),
        'participants' => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mrun_participants WHERE leader_id=%d", $uid)),
        'entries'      => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mrun_community_entries WHERE leader_id=%d", $uid)),
        'laps'         => (int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(laps),0) FROM {$wpdb->prefix}mrun_community_entries WHERE leader_id=%d", $uid)),
    ]);
}

// -------------------------------------------------------
// COMMUNITY DASHBOARD SHORTCODE (tabbed)
// -------------------------------------------------------
add_shortcode('mrun_community_dashboard', function() {
    if (!is_user_logged_in()) { wp_safe_redirect(home_url('/log-in/')); exit; }
    $user       = wp_get_current_user();
    $first_name = $user->first_name ?: $user->display_name;
    $uid        = get_current_user_id();
    ob_start(); ?>
<style>
.cm-wrap{max-width:1000px;margin:0 auto;padding:20px 20px 60px;font-family:inherit}
.cm-hero{background:linear-gradient(135deg,#0f3460,#16213e,#1a1a2e);border-radius:16px;padding:28px 36px;margin-bottom:22px;color:#fff;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
.cm-hero h1{font-size:1.45rem;font-weight:700;margin:0 0 4px}.cm-hero p{margin:0;opacity:.7;font-size:.88rem}
.cm-hero-badge{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.2);border-radius:50px;padding:6px 16px;font-size:.8rem;font-weight:500;white-space:nowrap}
.cm-tabs{display:flex;background:#fff;border-radius:12px;border:1px solid #eee;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.06);margin-bottom:24px;flex-wrap:wrap}
.cm-tab{flex:1;padding:13px 10px;text-align:center;font-size:.82rem;font-weight:500;color:#888;cursor:pointer;border:none;background:none;border-bottom:3px solid transparent;transition:all .15s;white-space:nowrap;min-width:80px}
.cm-tab:hover{color:#0f3460;background:#f0f4ff}.cm-tab.active{color:#0f3460;border-bottom-color:#0f3460;background:#eef2ff}
.cm-tab-icon{display:block;font-size:1.1rem;margin-bottom:2px}
.cm-panel{display:none}.cm-panel.active{display:block}
.cm-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-bottom:22px}
.cm-stat{background:#fff;border-radius:12px;padding:18px 16px;box-shadow:0 2px 12px rgba(0,0,0,.07);text-align:center;border-top:3px solid #0f3460}
.cm-stat-n{font-size:1.7rem;font-weight:700;color:#1a1a2e}.cm-stat-l{font-size:.72rem;color:#888;text-transform:uppercase;letter-spacing:.05em;margin-top:4px}
.cm-action-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:22px}
.cm-action-card{background:#fff;border-radius:12px;border:1px solid #eee;padding:18px 16px;box-shadow:0 2px 10px rgba(0,0,0,.05);cursor:pointer;transition:transform .15s,box-shadow .15s;text-align:center}
.cm-action-card:hover{transform:translateY(-2px);box-shadow:0 6px 20px rgba(0,0,0,.1)}
.cm-action-card-icon{font-size:1.8rem;margin-bottom:8px}.cm-action-card-title{font-size:.9rem;font-weight:600;color:#1a1a2e;margin:0 0 4px}.cm-action-card-desc{font-size:.78rem;color:#999;margin:0}
.cm-box{background:#fff;border-radius:12px;border:1px solid #eee;box-shadow:0 2px 10px rgba(0,0,0,.05);margin-bottom:20px;overflow:hidden}
.cm-box-head{padding:14px 18px;border-bottom:1px solid #f0f0f0;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px}
.cm-box-head-title{font-size:.9rem;font-weight:600;color:#1a1a2e}
.cm-add-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.cm-add-row input,.cm-add-row select{padding:7px 11px;border:1px solid #ddd;border-radius:7px;font-size:.83rem;min-width:130px;background:#fff}
.cm-add-row input:focus,.cm-add-row select:focus{outline:none;border-color:#0f3460}
.cm-add-row button{padding:7px 14px;background:#0f3460;color:#fff;border:none;border-radius:7px;font-size:.83rem;cursor:pointer;white-space:nowrap}
.cm-add-row button:hover{background:#0a2540}
.cm-table-wrap{overflow-x:auto}
.cm-table{width:100%;border-collapse:collapse}
.cm-table thead th{padding:10px 16px;text-align:left;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:#aaa;background:#fafafa;border-bottom:1px solid #f0f0f0}
.cm-table tbody td{padding:11px 16px;font-size:.86rem;border-bottom:1px solid #f7f7f7;color:#444}
.cm-table tbody tr:last-child td{border-bottom:none}.cm-table tbody tr:hover td{background:#fafafa}
.cm-del{background:none;border:none;color:#e53e3e;cursor:pointer;font-size:.78rem;padding:3px 8px;border-radius:5px}.cm-del:hover{background:#fff5f5}
.cm-team-badge{background:#dbeafe;color:#1e40af;font-size:.72rem;padding:2px 8px;border-radius:20px;font-weight:500}
.cm-laps-pill{display:inline-block;background:linear-gradient(90deg,#0f3460,#16213e);color:#fff;font-weight:600;padding:2px 9px;border-radius:20px;font-size:.78rem}
.cm-rank{display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:50%;font-weight:700;font-size:.85rem}
.cm-r1{background:linear-gradient(135deg,#FFD700,#FFA500);color:#fff}.cm-r2{background:linear-gradient(135deg,#C0C0C0,#A0A0A0);color:#fff}.cm-r3{background:linear-gradient(135deg,#CD7F32,#A0522D);color:#fff}.cm-ro{background:#f0f0f0;color:#555}
.cm-laps-n{font-weight:700;color:#0f3460}
.cm-filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding:12px 16px;border-bottom:1px solid #f0f0f0;background:#fafafa}
.cm-filters select{padding:7px 11px;border:1px solid #ddd;border-radius:7px;font-size:.83rem;background:#fff}
.cm-msg{padding:8px 16px;font-size:.82rem;display:none}
.cm-msg.ok{background:#f0fff4;color:#276749;border-bottom:1px solid #9ae6b4}.cm-msg.err{background:#fff5f5;color:#c53030;border-bottom:1px solid #fc8181}
.cm-empty,.cm-loading{text-align:center;padding:36px;color:#bbb;font-size:.88rem}
.cm-form-wrap{max-width:520px;margin:0 auto}
.cm-form-card{background:#fff;border-radius:14px;border:1px solid #e5e5e5;padding:28px 30px;box-shadow:0 2px 16px rgba(0,0,0,.07)}
.cm-form-title{font-size:1.05rem;font-weight:700;color:#1a1a2e;margin:0 0 20px}
.cm-fg{margin-bottom:15px}.cm-fl{display:block;font-size:11px;font-weight:600;color:#666;margin-bottom:5px;text-transform:uppercase;letter-spacing:.05em}
.cm-fi,.cm-fsel{width:100%;padding:9px 12px;border:1px solid #ddd;border-radius:8px;font-size:14px;background:#fff;color:#222;box-sizing:border-box}
.cm-fi:focus,.cm-fsel:focus{outline:none;border-color:#0f3460;box-shadow:0 0 0 3px rgba(15,52,96,.12)}
.cm-frow{display:flex;gap:12px}.cm-frow .cm-fg{flex:1}
.cm-submit-btn{width:100%;padding:11px;background:#0f3460;color:#fff;font-size:14px;font-weight:500;border:none;border-radius:8px;cursor:pointer;margin-top:4px}
.cm-submit-btn:disabled{opacity:.5;cursor:not-allowed}.cm-submit-btn:hover:not(:disabled){background:#0a2540}
.cm-form-ok{margin-top:12px;padding:10px 14px;border-radius:8px;font-size:13px;text-align:center;background:#f0fff4;color:#276749;border:1px solid #9ae6b4;display:none}
.cm-form-er{margin-top:12px;padding:10px 14px;border-radius:8px;font-size:13px;text-align:center;background:#fff5f5;color:#c53030;border:1px solid #fc8181;display:none}
.cm-req{color:#e53e3e}.cm-opt{color:#aaa;font-weight:400;font-size:11px;margin-left:4px;text-transform:none}
@media(max-width:600px){.cm-hero{padding:20px 18px}.cm-hero h1{font-size:1.2rem}.cm-tab{font-size:.75rem;padding:11px 6px}}
</style>

<div class="cm-wrap">
  <div class="cm-hero">
    <div><h1>Welcome, <?php echo esc_html($first_name); ?>! &#x1F91D;</h1><p>Manage your teams, participants and run entries.</p></div>
    <div class="cm-hero-badge">&#x1F3D8; Community Leader</div>
  </div>

  <div class="cm-tabs">
    <button class="cm-tab active" onclick="cmTab('dashboard')"><span class="cm-tab-icon">&#x1F4CA;</span>Dashboard</button>
    <button class="cm-tab" onclick="cmTab('log')"><span class="cm-tab-icon">&#x1F4DD;</span>Log Entry</button>
    <button class="cm-tab" onclick="cmTab('teams')"><span class="cm-tab-icon">&#x1F465;</span>Teams</button>
    <button class="cm-tab" onclick="cmTab('participants')"><span class="cm-tab-icon">&#x1F3C3;</span>Participants</button>
    <button class="cm-tab" onclick="cmTab('history')"><span class="cm-tab-icon">&#x1F4CB;</span>History</button>
    <button class="cm-tab" onclick="cmTab('leaderboard')"><span class="cm-tab-icon">&#x1F3C6;</span>Leaderboard</button>
  </div>

  <!-- DASHBOARD -->
  <div class="cm-panel active" id="cm-panel-dashboard">
    <div class="cm-stats">
      <div class="cm-stat"><div class="cm-stat-n" id="cm-st-teams">&mdash;</div><div class="cm-stat-l">Teams</div></div>
      <div class="cm-stat"><div class="cm-stat-n" id="cm-st-participants">&mdash;</div><div class="cm-stat-l">Participants</div></div>
      <div class="cm-stat"><div class="cm-stat-n" id="cm-st-entries">&mdash;</div><div class="cm-stat-l">Total Entries</div></div>
      <div class="cm-stat"><div class="cm-stat-n" id="cm-st-laps">&mdash;</div><div class="cm-stat-l">Total Laps</div></div>
    </div>
    <div class="cm-action-cards">
      <div class="cm-action-card" onclick="cmTab('log')"><div class="cm-action-card-icon">&#x1F4DD;</div><p class="cm-action-card-title">Log a Run</p><p class="cm-action-card-desc">Record laps for a participant</p></div>
      <div class="cm-action-card" onclick="cmTab('teams')"><div class="cm-action-card-icon">&#x1F465;</div><p class="cm-action-card-title">Manage Teams</p><p class="cm-action-card-desc">Add or remove teams</p></div>
      <div class="cm-action-card" onclick="cmTab('participants')"><div class="cm-action-card-icon">&#x1F3C3;</div><p class="cm-action-card-title">Manage Participants</p><p class="cm-action-card-desc">Add or remove participants</p></div>
      <div class="cm-action-card" onclick="cmTab('leaderboard')"><div class="cm-action-card-icon">&#x1F3C6;</div><p class="cm-action-card-title">Leaderboard</p><p class="cm-action-card-desc">Top participants by total laps</p></div>
    </div>
    <div class="cm-box">
      <div class="cm-box-head"><span class="cm-box-head-title">&#x1F550; Recent Entries</span><button style="background:none;border:none;color:#0f3460;font-size:.82rem;cursor:pointer" onclick="cmTab('history')">View all &rarr;</button></div>
      <div class="cm-table-wrap"><table class="cm-table"><thead><tr><th>Participant</th><th>Team</th><th>Date</th><th>Laps</th><th>Observer</th></tr></thead><tbody id="cm-recent-body"><tr><td colspan="5" class="cm-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- LOG ENTRY -->
  <div class="cm-panel" id="cm-panel-log">
    <div class="cm-form-wrap"><div class="cm-form-card">
      <p class="cm-form-title">&#x1F4DD; Log Participant Run Entry</p>
      <div class="cm-fg"><label class="cm-fl">Team <span class="cm-req">*</span></label><select class="cm-fsel" id="cm-log-team" onchange="cmFilterLogParticipants()"><option value="">Select team...</option></select></div>
      <div class="cm-fg"><label class="cm-fl">Participant <span class="cm-req">*</span></label><select class="cm-fsel" id="cm-log-participant"><option value="">Select participant...</option></select></div>
      <div class="cm-frow">
        <div class="cm-fg"><label class="cm-fl">Date <span class="cm-req">*</span></label><input class="cm-fi" type="date" id="cm-log-date"></div>
        <div class="cm-fg"><label class="cm-fl">Time <span class="cm-req">*</span></label><input class="cm-fi" type="time" id="cm-log-time"></div>
      </div>
      <div class="cm-fg"><label class="cm-fl">No. of Laps <span class="cm-req">*</span></label><input class="cm-fi" type="number" id="cm-log-laps" min="1" max="100" placeholder="Laps completed"></div>
      <div class="cm-fg"><label class="cm-fl">Observed By <span class="cm-req">*</span></label><input class="cm-fi" type="text" id="cm-log-obs" placeholder="Observer name"></div>
      <div class="cm-fg"><label class="cm-fl">Notes <span class="cm-opt">(optional)</span></label><input class="cm-fi" type="text" id="cm-log-notes" placeholder="Any notes..."></div>
      <button class="cm-submit-btn" id="cm-log-btn" onclick="cmSubmitEntry()">Submit Entry</button>
      <div class="cm-form-ok" id="cm-log-ok">&#10003; Run logged successfully!</div>
      <div class="cm-form-er" id="cm-log-er"></div>
    </div></div>
  </div>

  <!-- TEAMS -->
  <div class="cm-panel" id="cm-panel-teams">
    <div class="cm-box">
      <div class="cm-box-head">
        <span class="cm-box-head-title">&#x1F465; Teams</span>
        <div class="cm-add-row"><input type="text" id="cm-new-team" placeholder="Team name (e.g. Riverside Runners)" onkeydown="if(event.key==='Enter')cmAddTeam()"><button onclick="cmAddTeam()">+ Add Team</button></div>
      </div>
      <div class="cm-msg" id="cm-team-msg"></div>
      <div class="cm-table-wrap"><table class="cm-table"><thead><tr><th>Team Name</th><th>Participants</th><th>Created</th><th></th></tr></thead><tbody id="cm-team-body"><tr><td colspan="4" class="cm-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- PARTICIPANTS -->
  <div class="cm-panel" id="cm-panel-participants">
    <div class="cm-box">
      <div class="cm-box-head">
        <span class="cm-box-head-title">&#x1F3C3; Participants</span>
        <div class="cm-add-row"><select id="cm-par-team-sel"><option value="">Select team...</option></select><input type="text" id="cm-new-participant" placeholder="Participant name" onkeydown="if(event.key==='Enter')cmAddParticipant()"><button onclick="cmAddParticipant()">+ Add Participant</button></div>
      </div>
      <div class="cm-msg" id="cm-participant-msg"></div>
      <div class="cm-filters"><select id="cm-par-filter" onchange="cmRenderParticipants()"><option value="">All Teams</option></select></div>
      <div class="cm-table-wrap"><table class="cm-table"><thead><tr><th>Participant Name</th><th>Team</th><th>Created</th><th></th></tr></thead><tbody id="cm-participant-body"><tr><td colspan="4" class="cm-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- HISTORY -->
  <div class="cm-panel" id="cm-panel-history">
    <div class="cm-box">
      <div class="cm-box-head"><span class="cm-box-head-title">&#x1F4CB; Run History</span></div>
      <div class="cm-filters"><select id="cm-hist-filter" onchange="cmLoadHistory()"><option value="">All Teams</option></select></div>
      <div class="cm-table-wrap"><table class="cm-table"><thead><tr><th>#</th><th>Participant</th><th>Team</th><th>Date/Time</th><th>Laps</th><th>Observer</th><th>Notes</th></tr></thead><tbody id="cm-history-body"><tr><td colspan="7" class="cm-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- LEADERBOARD -->
  <div class="cm-panel" id="cm-panel-leaderboard">
    <div class="cm-box">
      <div class="cm-box-head"><span class="cm-box-head-title">&#x1F3C6; Participant Leaderboard</span></div>
      <div class="cm-filters"><select id="cm-lb-filter" onchange="cmLoadLeaderboard()"><option value="">All Teams</option></select></div>
      <div class="cm-table-wrap"><table class="cm-table"><thead><tr><th style="width:50px">Rank</th><th>Participant</th><th>Team</th><th>Total Laps</th><th>Avg Laps</th><th>Entries</th><th>Last Entry</th></tr></thead><tbody id="cm-lb-body"><tr><td colspan="7" class="cm-loading">&#x23F3; Loading...</td></tr></tbody></table></div>
      <div style="text-align:right;font-size:.72rem;color:#aaa;padding:10px 16px" id="cm-lb-updated"></div>
    </div>
  </div>
</div>

<script>
(function(){
  var nc=(typeof MRUN_NONCE!=='undefined')?MRUN_NONCE:'';
  var LID=<?php echo intval($uid); ?>;
  var allTeams=[], allParticipants=[];

  function esc(s){if(!s)return'';return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
  function fmt(d){return d?d.split(' ')[0]:'';}
  function api(url,opts){return fetch('/wp-json/20mrun/v1'+url,Object.assign({credentials:'include',headers:{'Content-Type':'application/json','X-WP-Nonce':nc}},opts||{}));}
  function showMsg(id,text,type){var el=document.getElementById(id);el.textContent=text;el.className='cm-msg '+type;el.style.display='block';setTimeout(function(){el.style.display='none';},3500);}

  window.cmTab=function(name){
    document.querySelectorAll('.cm-tab').forEach(function(t){t.classList.remove('active');});
    document.querySelectorAll('.cm-panel').forEach(function(p){p.classList.remove('active');});
    var map={dashboard:0,log:1,teams:2,participants:3,history:4,leaderboard:5};
    var tabs=document.querySelectorAll('.cm-tab');
    if(tabs[map[name]]) tabs[map[name]].classList.add('active');
    var panel=document.getElementById('cm-panel-'+name);if(panel) panel.classList.add('active');
    if(name==='history') cmLoadHistory();
    if(name==='leaderboard') cmLoadLeaderboard();
  };

  function loadStats(){api('/community/stats').then(function(r){return r.json();}).then(function(d){document.getElementById('cm-st-teams').textContent=d.teams||0;document.getElementById('cm-st-participants').textContent=d.participants||0;document.getElementById('cm-st-entries').textContent=d.entries||0;document.getElementById('cm-st-laps').textContent=(d.laps||0).toLocaleString();}).catch(function(){});}

  function loadTeams(){
    api('/community/teams').then(function(r){return r.json();}).then(function(data){
      allTeams=Array.isArray(data)?data:[];renderTeams();syncTeamDropdowns();
    }).catch(function(){});
  }

  function renderTeams(){
    var tbody=document.getElementById('cm-team-body');
    if(!allTeams.length){tbody.innerHTML='<tr><td colspan="4" class="cm-empty">No teams yet. Add one above.</td></tr>';return;}
    tbody.innerHTML=allTeams.map(function(t){return '<tr><td><strong>'+esc(t.name)+'</strong></td><td>'+t.participant_count+'</td><td>'+fmt(t.created_at)+'</td><td><button class="cm-del" onclick="cmDeleteTeam('+t.id+',\''+esc(t.name)+'\')">&#x1F5D1; Delete</button></td></tr>';}).join('');
  }

  function syncTeamDropdowns(){
    ['cm-par-team-sel','cm-log-team','cm-par-filter','cm-hist-filter','cm-lb-filter'].forEach(function(id){
      var sel=document.getElementById(id);if(!sel)return;
      var prev=sel.value;var isFilter=(id==='cm-par-filter'||id==='cm-hist-filter'||id==='cm-lb-filter');
      sel.innerHTML=isFilter?'<option value="">All Teams</option>':'<option value="">Select team...</option>';
      allTeams.forEach(function(t){var o=document.createElement('option');o.value=t.id;o.textContent=t.name;sel.appendChild(o);});
      if(prev) sel.value=prev;
    });
  }

  window.cmAddTeam=function(){
    var name=document.getElementById('cm-new-team').value.trim();
    if(!name){showMsg('cm-team-msg','Please enter a team name.','err');return;}
    api('/community/teams',{method:'POST',body:JSON.stringify({name:name})}).then(function(r){return r.json();}).then(function(d){
      if(d.success){document.getElementById('cm-new-team').value='';allTeams.push({id:d.id,name:d.name,participant_count:0,created_at:d.created_at||''});allTeams.sort(function(a,b){return a.name.localeCompare(b.name);});renderTeams();syncTeamDropdowns();loadStats();showMsg('cm-team-msg','Team "'+name+'" added.','ok');}
      else showMsg('cm-team-msg',d.message||'Error.','err');
    }).catch(function(){showMsg('cm-team-msg','Network error.','err');});
  };

  window.cmDeleteTeam=function(id,name){
    if(!confirm('Delete team "'+name+'" and all its participants and entries?')) return;
    api('/community/teams/'+id,{method:'DELETE'}).then(function(r){return r.json();}).then(function(d){
      if(d.success){allTeams=allTeams.filter(function(t){return t.id!=id;});allParticipants=allParticipants.filter(function(p){return p.team_id!=id;});renderTeams();renderParticipants();syncTeamDropdowns();loadStats();loadRecent();}
    }).catch(function(){});
  };

  function loadParticipants(){
    api('/community/participants').then(function(r){return r.json();}).then(function(data){
      allParticipants=Array.isArray(data)?data:[];renderParticipants();syncParticipantDropdown();
    }).catch(function(){});
  }

  function renderParticipants(){
    var filter=document.getElementById('cm-par-filter')?document.getElementById('cm-par-filter').value:'';
    var list=filter?allParticipants.filter(function(p){return p.team_id==filter;}):allParticipants;
    var tbody=document.getElementById('cm-participant-body');
    if(!list.length){tbody.innerHTML='<tr><td colspan="4" class="cm-empty">No participants yet. Add one above.</td></tr>';return;}
    tbody.innerHTML=list.map(function(p){return '<tr><td>'+esc(p.name)+'</td><td><span class="cm-team-badge">'+esc(p.team_name)+'</span></td><td>'+fmt(p.created_at)+'</td><td><button class="cm-del" onclick="cmDeleteParticipant('+p.id+',\''+esc(p.name)+'\')">&#x1F5D1; Delete</button></td></tr>';}).join('');
  }
  window.cmRenderParticipants=renderParticipants;

  function syncParticipantDropdown(){
    var sel=document.getElementById('cm-log-participant');if(!sel)return;
    var prev=sel.value;sel.innerHTML='<option value="">Select participant...</option>';
    var teamFilter=document.getElementById('cm-log-team')?document.getElementById('cm-log-team').value:'';
    var list=teamFilter?allParticipants.filter(function(p){return p.team_id==teamFilter;}):allParticipants;
    list.forEach(function(p){var o=document.createElement('option');o.value=p.id;o.textContent=p.name;sel.appendChild(o);});
    if(prev) sel.value=prev;
  }
  window.cmFilterLogParticipants=function(){syncParticipantDropdown();};

  window.cmAddParticipant=function(){
    var name=document.getElementById('cm-new-participant').value.trim();
    var tid=parseInt(document.getElementById('cm-par-team-sel').value)||0;
    if(!name||!tid){showMsg('cm-participant-msg','Please select a team and enter a participant name.','err');return;}
    api('/community/participants',{method:'POST',body:JSON.stringify({name:name,team_id:tid})}).then(function(r){return r.json();}).then(function(d){
      if(d.success){document.getElementById('cm-new-participant').value='';allParticipants.push({id:d.id,name:d.name,team_id:d.team_id,team_name:d.team_name,created_at:d.created_at||''});allParticipants.sort(function(a,b){return a.team_name.localeCompare(b.team_name)||a.name.localeCompare(b.name);});renderParticipants();syncParticipantDropdown();var tm=allTeams.find(function(t){return t.id==tid;});if(tm)tm.participant_count=(parseInt(tm.participant_count)||0)+1;renderTeams();loadStats();showMsg('cm-participant-msg','Participant "'+name+'" added.','ok');}
      else showMsg('cm-participant-msg',d.message||'Error.','err');
    }).catch(function(){showMsg('cm-participant-msg','Network error.','err');});
  };

  window.cmDeleteParticipant=function(id,name){
    if(!confirm('Delete participant "'+name+'" and all their entries?')) return;
    api('/community/participants/'+id,{method:'DELETE'}).then(function(r){return r.json();}).then(function(d){
      if(d.success){var p=allParticipants.find(function(x){return x.id==id;});allParticipants=allParticipants.filter(function(x){return x.id!=id;});if(p){var tm=allTeams.find(function(t){return t.id==p.team_id;});if(tm)tm.participant_count=Math.max(0,(parseInt(tm.participant_count)||0)-1);renderTeams();}renderParticipants();syncParticipantDropdown();loadStats();loadRecent();}
    }).catch(function(){});
  };

  (function initDatetime(){
    var p=function(n){return String(n).padStart(2,'0');};
    function today(){var n=new Date();return n.getFullYear()+'-'+p(n.getMonth()+1)+'-'+p(n.getDate());}
    function nowt(){var n=new Date();return p(n.getHours())+':'+p(n.getMinutes());}
    var de=document.getElementById('cm-log-date'),te=document.getElementById('cm-log-time');
    if(!de||!te)return;de.value=today();de.max=today();te.value=nowt();te.max=nowt();
    de.addEventListener('change',function(){if(de.value===today()){te.max=nowt();if(te.value>nowt())te.value=nowt();}else te.max='';});
  })();

  window.cmSubmitEntry=function(){
    var ok=document.getElementById('cm-log-ok'),er=document.getElementById('cm-log-er');
    ok.style.display='none';er.style.display='none';
    var pid=parseInt(document.getElementById('cm-log-participant').value)||0;
    var de=document.getElementById('cm-log-date'),te=document.getElementById('cm-log-time');
    var lv=parseInt(document.getElementById('cm-log-laps').value)||0;
    var ov=document.getElementById('cm-log-obs').value.trim();
    var nv=document.getElementById('cm-log-notes').value.trim();
    function showErr(m){er.textContent=m;er.style.display='block';}
    if(!pid){showErr('Please select a participant.');return;}
    if(!de.value){showErr('Please select a date.');return;}
    if(!te.value){showErr('Please enter a time.');return;}
    if(new Date(de.value+'T'+te.value)>new Date()){showErr('Cannot log a future time.');return;}
    if(!lv||lv<1){showErr('Please enter valid laps.');return;}
    if(!ov){showErr('Please enter an observer name.');return;}
    if(!nc){showErr('Session error — please refresh.');return;}
    var pp=de.value.split('-');var dt=pp[2]+'/'+pp[1]+'/'+pp[0]+' '+te.value;
    var btn=document.getElementById('cm-log-btn');btn.disabled=true;btn.textContent='Submitting...';
    api('/community/submit-entry',{method:'POST',body:JSON.stringify({participant_id:pid,datetime:dt,laps:lv,observer:ov,notes:nv})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.success){ok.style.display='block';document.getElementById('cm-log-participant').value='';document.getElementById('cm-log-laps').value='';document.getElementById('cm-log-obs').value='';document.getElementById('cm-log-notes').value='';loadStats();loadRecent();}
      else showErr(d.message||'Submission failed.');
    }).catch(function(e){showErr('Network error: '+e.message);}).finally(function(){btn.disabled=false;btn.textContent='Submit Entry';});
  };

  function loadRecent(){
    api('/community/history').then(function(r){return r.json();}).then(function(data){
      data=Array.isArray(data)?data:[];var tbody=document.getElementById('cm-recent-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="5" class="cm-empty">No entries yet.</td></tr>';return;}
      tbody.innerHTML=data.slice(0,10).map(function(e){return '<tr><td>'+esc(e.participant_name)+'</td><td><span class="cm-team-badge">'+esc(e.team_name)+'</span></td><td>'+fmt(e.created_at)+'</td><td><span class="cm-laps-pill">'+e.laps+' laps</span></td><td>'+esc(e.observer)+'</td></tr>';}).join('');
    }).catch(function(){});
  }

  window.cmLoadHistory=function(){
    var tf=document.getElementById('cm-hist-filter').value;
    api('/community/history'+(tf?'?team_id='+tf:'')).then(function(r){return r.json();}).then(function(data){
      data=Array.isArray(data)?data:[];var tbody=document.getElementById('cm-history-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="7" class="cm-empty">No entries yet.</td></tr>';return;}
      tbody.innerHTML=data.map(function(e,i){return '<tr><td style="color:#aaa;font-size:.8rem">'+(i+1)+'</td><td>'+esc(e.participant_name)+'</td><td><span class="cm-team-badge">'+esc(e.team_name)+'</span></td><td>'+esc(e.datetime)+'</td><td><span class="cm-laps-pill">'+e.laps+' laps</span></td><td>'+esc(e.observer)+'</td><td style="color:#888">'+(e.notes?esc(e.notes):'<span style="color:#ddd">&mdash;</span>')+'</td></tr>';}).join('');
    }).catch(function(){});
  };

  window.cmLoadLeaderboard=function(){
    var tf=document.getElementById('cm-lb-filter').value;
    fetch('/wp-json/20mrun/v1/community/leaderboard?leader_id='+LID+(tf?'&team_id='+tf:''),{credentials:'same-origin'})
    .then(function(r){return r.json();}).then(function(data){
      data=Array.isArray(data)?data:[];var tbody=document.getElementById('cm-lb-body');
      if(!data.length){tbody.innerHTML='<tr><td colspan="7" class="cm-empty">No entries yet.</td></tr>';return;}
      tbody.innerHTML=data.map(function(r,i){var rank=i+1;var bc=rank===1?'cm-r1':rank===2?'cm-r2':rank===3?'cm-r3':'cm-ro';var medal=rank===1?'&#x1F947;':rank===2?'&#x1F948;':rank===3?'&#x1F949;':rank;var last=r.last_entry?r.last_entry.split(' ')[0]:'&mdash;';return '<tr><td><span class="cm-rank '+bc+'">'+medal+'</span></td><td>'+esc(r.participant_name)+'</td><td><span class="cm-team-badge">'+esc(r.team_name)+'</span></td><td><span class="cm-laps-n">'+r.total_laps+'</span></td><td>'+r.avg_laps+'</td><td>'+r.entries+'</td><td>'+last+'</td></tr>';}).join('');
      document.getElementById('cm-lb-updated').textContent='Last updated: '+new Date().toLocaleString();
    }).catch(function(){});
  };

  loadStats();loadTeams();loadParticipants();loadRecent();
})();
</script>
    <?php return ob_get_clean();
});

// -------------------------------------------------------
// MY PORTALS PAGE SHORTCODE
// -------------------------------------------------------
add_shortcode('mrun_portals', function() {
    if (!is_user_logged_in()) {
        wp_safe_redirect(home_url('/log-in/?redirect_to=/my-portals/'));
        exit;
    }

    $user       = wp_get_current_user();
    $first_name = $user->first_name ?: $user->display_name;

    $portal_map = [
        'individual_runner'  => [
            'label' => 'Individual Runner',
            'desc'  => 'Track your laps, view run history and climb the individual leaderboard.',
            'url'   => '/individual-dashboard/',
            'icon'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="5" r="3"/><path d="M6.5 9.5L5 20h4l1-5 2 3 2-3 1 5h4L17.5 9.5"/></svg>',
            'color' => 'var(--ast-global-color-0,#4a8c2a)',
        ],
        'school_coordinator' => [
            'label' => 'School Coordinator',
            'desc'  => 'Manage classes, students and track school-wide running performance.',
            'url'   => '/school-dashboard/',
            'icon'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>',
            'color' => '#2563eb',
        ],
        'community_leader'   => [
            'label' => 'Community Leader',
            'desc'  => 'Organise teams, track group entries and manage community leaderboards.',
            'url'   => '/community-dashboard/',
            'icon'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
            'color' => '#7c3aed',
        ],
    ];

    $user_portals = [];
    foreach ($portal_map as $role => $info) {
        if (in_array($role, (array) $user->roles)) {
            $user_portals[$role] = $info;
        }
    }

    ob_start(); ?>
<style>
.mp-wrap{min-height:80vh;background:#f7faf5;font-family:'DM Sans',sans-serif}
.mp-header{background:var(--ast-global-color-0,#4a8c2a);padding:48px 60px 40px}
.mp-header h1{font-size:1.8rem;font-weight:700;color:#fff;margin:0 0 6px;letter-spacing:-.03em}
.mp-header p{color:rgba(255,255,255,.8);font-size:1rem;margin:0}
.mp-body{padding:48px 60px}
.mp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:24px;max-width:1100px}
.mp-card{background:#fff;border-radius:16px;border:1px solid #e8ede5;padding:32px;text-decoration:none;display:flex;flex-direction:column;gap:16px;transition:all .2s;box-shadow:0 2px 8px rgba(0,0,0,.04)}
.mp-card:hover{transform:translateY(-3px);box-shadow:0 12px 32px rgba(0,0,0,.1);border-color:transparent}
.mp-card-icon{width:52px;height:52px;border-radius:12px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.mp-card-icon svg{width:24px;height:24px}
.mp-card-label{font-size:1.05rem;font-weight:700;color:#1c2b1a;letter-spacing:-.02em;margin:0}
.mp-card-desc{font-size:.875rem;color:#6b7d63;line-height:1.6;margin:0;flex:1}
.mp-card-cta{display:inline-flex;align-items:center;gap:6px;font-size:.82rem;font-weight:600;padding:8px 16px;border-radius:8px;color:#fff;align-self:flex-start;transition:opacity .15s}
.mp-card-cta:hover{opacity:.88}
.mp-card-cta svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:2.5;stroke-linecap:round;stroke-linejoin:round}
.mp-empty{text-align:center;padding:60px 20px;color:#6b7d63}
.mp-empty h2{font-size:1.3rem;font-weight:700;color:#1c2b1a;margin:0 0 8px}
.mp-empty p{font-size:.9rem;margin:0 0 24px;line-height:1.6}
.mp-empty a{display:inline-block;padding:11px 24px;background:var(--ast-global-color-0,#4a8c2a);color:#fff;border-radius:9px;text-decoration:none;font-weight:600;font-size:.875rem}
@media(max-width:768px){.mp-header{padding:36px 24px 32px}.mp-body{padding:32px 24px}.mp-header h1{font-size:1.4rem}}
</style>
<div class="mp-wrap">
  <div class="mp-header">
    <h1>Welcome back, <?php echo esc_html($first_name); ?></h1>
    <p>Choose a portal to manage your 20m Run activity</p>
  </div>
  <div class="mp-body">
    <?php if (empty($user_portals)) : ?>
    <div class="mp-empty">
      <h2>No portals yet</h2>
      <p>You haven't purchased a portal subscription yet. Visit our services page to get started.</p>
      <a href="/services/">Browse Portals</a>
    </div>
    <?php else : ?>
    <div class="mp-grid">
      <?php foreach ($user_portals as $role => $info) : ?>
      <a class="mp-card" href="<?php echo esc_url($info['url']); ?>">
        <div class="mp-card-icon" style="background:<?php echo esc_attr($info['color']); ?>20;color:<?php echo esc_attr($info['color']); ?>">
          <?php echo $info['icon']; ?>
        </div>
        <div>
          <p class="mp-card-label"><?php echo esc_html($info['label']); ?></p>
          <p class="mp-card-desc"><?php echo esc_html($info['desc']); ?></p>
        </div>
        <span class="mp-card-cta" style="background:<?php echo esc_attr($info['color']); ?>">
          Go to portal
          <svg viewBox="0 0 24 24"><polyline points="9,18 15,12 9,6"/></svg>
        </span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</div>
    <?php return ob_get_clean();
});


// -------------------------------------------------------
// WPUM ACCOUNT TABS — ORDER HISTORY & PAYMENT HISTORY
// -------------------------------------------------------

// Add the two new tabs to the WPUM account page
add_filter('wpum_account_page_tabs', 'mrun_add_order_payment_tabs', 25);
function mrun_add_order_payment_tabs($tabs) {
    if (!is_user_logged_in()) return $tabs;
    if (!function_exists('wc_get_orders')) return $tabs;
    $tabs['order_history']   = array('title' => 'Order History',   'priority' => 30);
    $tabs['payment_history'] = array('title' => 'Payment History', 'priority' => 40);
    return $tabs;
}

// Shared styles for order/payment tables (printed once per page)
function mrun_order_table_styles() {
    static $printed = false;
    if ($printed) return;
    $printed = true;
    echo '<style>
    .mrun-ot-wrap{overflow-x:auto;margin-top:8px}
    .mrun-ot{width:100%;border-collapse:collapse;font-size:.88rem}
    .mrun-ot thead th{padding:10px 14px;text-align:left;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:#aaa;background:#fafafa;border-bottom:2px solid #f0f0f0}
    .mrun-ot tbody td{padding:11px 14px;border-bottom:1px solid #f5f5f5;color:#444;vertical-align:middle}
    .mrun-ot tbody tr:last-child td{border-bottom:none}
    .mrun-ot tbody tr:hover td{background:#fafafa}
    .mrun-os{display:inline-block;padding:3px 10px;border-radius:20px;font-size:.72rem;font-weight:600;text-transform:capitalize}
    .mrun-os-completed{background:#d1fae5;color:#065f46}
    .mrun-os-processing{background:#dbeafe;color:#1e40af}
    .mrun-os-pending-payment,.mrun-os-pending{background:#fef9c3;color:#854d0e}
    .mrun-os-cancelled,.mrun-os-refunded{background:#fee2e2;color:#991b1b}
    .mrun-os-on-hold{background:#f3e8ff;color:#6b21a8}
    .mrun-ov{display:inline-block;padding:4px 12px;background:#4f46e5;color:#fff!important;border-radius:6px;font-size:.75rem;text-decoration:none!important;font-weight:500}
    .mrun-ov:hover{background:#3730a3}
    .mrun-oe{text-align:center;padding:48px 20px;color:#bbb;font-size:.88rem}
    </style>';
}

// Get WooCommerce orders for the current user
function mrun_get_user_orders($status_filter = null) {
    if (!function_exists('wc_get_orders')) return [];
    $args = array(
        'customer' => get_current_user_id(),
        'limit'    => 50,
        'orderby'  => 'date',
        'order'    => 'DESC',
        'status'   => $status_filter ?: array_keys(wc_get_order_statuses()),
    );
    return wc_get_orders($args);
}

// Render Order History tab content
function mrun_render_order_history_content() {
    mrun_order_table_styles();
    $orders = mrun_get_user_orders();
    if (empty($orders)) {
        echo '<div class="mrun-oe"><div style="font-size:2rem;margin-bottom:10px">&#x1F6CD;</div><p>No orders found.</p></div>';
        return;
    }
    echo '<div class="mrun-ot-wrap"><table class="mrun-ot">';
    echo '<thead><tr><th>Order</th><th>Date</th><th>Product(s)</th><th>Total</th><th>Status</th><th></th></tr></thead>';
    echo '<tbody>';
    foreach ($orders as $order) {
        $status   = $order->get_status();
        $scls     = 'mrun-os-' . $status;
        $slbl     = wc_get_order_status_name($status);
        $products = implode(', ', array_map(function($i) { return $i->get_name(); }, $order->get_items()));
        $date     = $order->get_date_created() ? $order->get_date_created()->date('d M Y') : '';
        echo '<tr>';
        echo '<td><strong>#' . esc_html($order->get_order_number()) . '</strong></td>';
        echo '<td>' . esc_html($date) . '</td>';
        echo '<td style="max-width:200px">' . esc_html($products) . '</td>';
        echo '<td><strong>' . $order->get_formatted_order_total() . '</strong></td>';
        echo '<td><span class="mrun-os ' . esc_attr($scls) . '">' . esc_html($slbl) . '</span></td>';
        echo '<td><a class="mrun-ov" href="' . esc_url($order->get_view_order_url()) . '">View</a></td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

// Render Payment History tab content
function mrun_render_payment_history_content() {
    mrun_order_table_styles();
    $orders = mrun_get_user_orders(array('completed', 'processing'));
    if (empty($orders)) {
        echo '<div class="mrun-oe"><div style="font-size:2rem;margin-bottom:10px">&#x1F4B3;</div><p>No payment records found.</p></div>';
        return;
    }
    echo '<div class="mrun-ot-wrap"><table class="mrun-ot">';
    echo '<thead><tr><th>Order</th><th>Date Paid</th><th>Product(s)</th><th>Amount</th><th>Payment Method</th><th>Transaction ID</th><th>Status</th></tr></thead>';
    echo '<tbody>';
    foreach ($orders as $order) {
        $dp       = $order->get_date_paid();
        $ds       = $dp ? $dp->date('d M Y') : ($order->get_date_created() ? $order->get_date_created()->date('d M Y') : '');
        $tid      = $order->get_transaction_id() ?: '&mdash;';
        $status   = $order->get_status();
        $scls     = 'mrun-os-' . $status;
        $slbl     = wc_get_order_status_name($status);
        $method   = $order->get_payment_method_title() ?: '&mdash;';
        $products = implode(', ', array_map(function($i) { return $i->get_name(); }, $order->get_items()));
        echo '<tr>';
        echo '<td><strong>#' . esc_html($order->get_order_number()) . '</strong></td>';
        echo '<td>' . esc_html($ds) . '</td>';
        echo '<td style="max-width:180px">' . esc_html($products) . '</td>';
        echo '<td><strong>' . $order->get_formatted_order_total() . '</strong></td>';
        echo '<td>' . esc_html($method) . '</td>';
        echo '<td style="font-size:.78rem;color:#888">' . esc_html($tid) . '</td>';
        echo '<td><span class="mrun-os ' . esc_attr($scls) . '">' . esc_html($slbl) . '</span></td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

// Hook into ALL possible WPUM tab content action patterns
// Covers WPUM 2.9.x and all known hook name variations
add_action('wpum_account_tab_content_order_history',   'mrun_render_order_history_content');
add_action('wpum_account_tab_content_payment_history', 'mrun_render_payment_history_content');
add_action('wpum_account_content_order_history',       'mrun_render_order_history_content');
add_action('wpum_account_content_payment_history',     'mrun_render_payment_history_content');
add_action('wpum_account_tab_order_history',           'mrun_render_order_history_content');
add_action('wpum_account_tab_payment_history',         'mrun_render_payment_history_content');

// -------------------------------------------------------
// ACCOUNT PAGE HEADER INJECTION
// -------------------------------------------------------
add_action('wp_footer', function() {
    global $post;
    if (!$post || $post->post_name !== 'account') return;
    $logout_url = wp_logout_url('/');
    ?>
<script>
(function() {
  function injectAccountHeader() {
    var site = document.querySelector('.site-content, .ast-container');
    if (!site || document.querySelector('.acct-injected-header')) return;
    var logoutLink = document.querySelector('a[href*="action=logout"]');
    var logoutHref = logoutLink ? logoutLink.href : '<?php echo esc_js($logout_url); ?>';
    var path = window.location.pathname;
    var activeTab = 'settings';
    if (path.indexOf('password') > -1) activeTab = 'password';
    else if (path.indexOf('profile') > -1 || path.indexOf('view') > -1) activeTab = 'view';
    else if (path.indexOf('order_history') > -1) activeTab = 'order_history';
    else if (path.indexOf('payment_history') > -1) activeTab = 'payment_history';

    var headerEl = document.createElement('div');
    headerEl.className = 'acct-injected-header';
    headerEl.innerHTML =
      '<div class="acct-header-left">'
      + '<div class="acct-brand"><div class="acct-brand-mark"><svg viewBox="0 0 24 24"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg></div><span class="acct-brand-name">20m Run</span></div>'
      + '<div class="acct-sep"></div>'
      + '<div><p class="acct-header-title">My Account</p><p class="acct-header-sub">Manage your profile and settings</p></div>'
      + '</div>'
      + '<div class="acct-header-right">'
      + '<a class="acct-portal-btn" href="/my-portals/"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>My Portals</a>'
      + '<a class="acct-logout-btn" href="' + logoutHref + '"><svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>Sign out</a>'
      + '</div>';

    var navEl = document.createElement('div');
    navEl.className = 'acct-injected-nav';
    navEl.innerHTML =
      '<a href="/account/settings" class="' + (activeTab==='settings'?'acct-active':'') + '">Settings</a>'
      + '<a href="/account/password" class="' + (activeTab==='password'?'acct-active':'') + '">Password</a>'
      + '<a href="/profile/" class="' + (activeTab==='view'?'acct-active':'') + '">View Profile</a>'
      + '<a href="/my-portals/">My Portals</a>'
      + '<a href="/account/order_history" class="' + (activeTab==="order_history"?'acct-active':'') + '">Order History</a>'
      + '<a href="/account/payment_history" class="' + (activeTab==="payment_history"?'acct-active':'') + '">Payment History</a>';
	  
    var formWrap = document.createElement('div');
    formWrap.className = 'acct-form-wrap';
    while (site.firstChild) formWrap.appendChild(site.firstChild);
    site.innerHTML = '';
    site.appendChild(headerEl);
    site.appendChild(navEl);
    site.appendChild(formWrap);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', injectAccountHeader);
  } else {
    injectAccountHeader();
  }
})();
</script>
    <?php
});

// -------------------------------------------------------
// PROFILE PAGE — DISABLE ASTRA SITE HEADER
// -------------------------------------------------------
add_action('template_redirect', function() {
    global $post;
    if (!$post || $post->post_name !== 'profile') return;
    // Disable Astra global header for profile page
    add_filter('astra_header_enabled', '__return_false');
    add_filter('astra_footer_enabled', '__return_false');
    // Also disable via meta filter
    add_filter('get_post_metadata', function($val, $object_id, $meta_key, $single) use ($post) {
        if ($object_id === $post->ID && $meta_key === 'ast-global-header-display') {
            return $single ? 'disabled' : ['disabled'];
        }
        if ($object_id === $post->ID && $meta_key === 'footer-sml-layout') {
            return $single ? 'disabled' : ['disabled'];
        }
        return $val;
    }, 10, 4);
});

// -------------------------------------------------------
// PROFILE PAGE HEADER INJECTION
// -------------------------------------------------------
add_action('wp_footer', function() {
    global $post;
    if (!$post || $post->post_name !== 'profile') return;
    $logout_url = wp_logout_url('/');
    ?>
<style>
/* Profile page — reuse account page styles */
body{background:#f7faf5!important}
.site-content,.ast-container,.entry-content,.ast-separate-container .ast-article-post{padding:0!important;margin:0!important;background:transparent!important;max-width:100%!important}
.ast-container{padding-left:0!important;padding-right:0!important}
html,body{font-family:'DM Sans',sans-serif!important}
.acct-injected-header{background:#f0f5ec;border-bottom:1px solid #dce8d4;padding:24px 60px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px}
.acct-header-left{display:flex;align-items:center;gap:14px}
.acct-brand{display:flex;align-items:center;gap:9px}
.acct-brand-mark{width:32px;height:32px;background:var(--ast-global-color-0,#4a8c2a);border-radius:8px;display:flex;align-items:center;justify-content:center}
.acct-brand-mark svg{width:15px;height:15px;fill:none;stroke:#fff;stroke-width:2.5;stroke-linecap:round;stroke-linejoin:round}
.acct-brand-name{font-size:.85rem;font-weight:700;color:#1c2b1a}
.acct-sep{width:1px;height:22px;background:#ccdfc0}
.acct-header-title{font-size:1rem;font-weight:700;color:#1c2b1a;margin:0}
.acct-header-sub{font-size:.75rem;color:#6b7d63;margin:0}
.acct-header-right{display:flex;align-items:center;gap:10px}
.acct-portal-btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;background:var(--ast-global-color-0,#4a8c2a);color:#fff!important;border-radius:8px;text-decoration:none!important;font-size:.75rem;font-weight:600;transition:opacity .15s}
.acct-portal-btn:hover{opacity:.88}
.acct-portal-btn svg{width:12px;height:12px;fill:none;stroke:#fff;stroke-width:2.5;stroke-linecap:round;stroke-linejoin:round}
.acct-logout-btn{display:inline-flex;align-items:center;gap:6px;padding:7px 13px;border:1px solid #ccdfc0;border-radius:8px;color:#6b7d63!important;text-decoration:none!important;font-size:.75rem;font-weight:500;transition:all .15s}
.acct-logout-btn:hover{color:#1c2b1a!important;border-color:#4a8c2a}
.acct-logout-btn svg{width:12px;height:12px;fill:none;stroke:currentColor;stroke-width:2.5;stroke-linecap:round;stroke-linejoin:round}
.acct-injected-nav{background:#fff;border-bottom:1px solid #e8ede5;padding:0 60px;display:flex;overflow-x:auto}
.acct-injected-nav a{padding:12px 16px;font-size:.8rem;font-weight:500;text-decoration:none!important;color:#6b7d63!important;border-bottom:2px solid transparent;white-space:nowrap;transition:all .15s}
.acct-injected-nav a:hover{color:#1c2b1a!important}
.acct-injected-nav a.acct-active{color:var(--ast-global-color-0,#4a8c2a)!important;border-bottom-color:var(--ast-global-color-0,#4a8c2a);font-weight:600}
.acct-form-wrap{padding:36px 60px;max-width:760px}
/* WPUM profile form overrides */
.wpum-profile-template,.wpum-template,.wpum-user-profile{background:transparent!important}
.wpum-profile-header,.wpum-cover-image{border-radius:14px!important;overflow:hidden!important;margin-bottom:20px!important}
.wpum-user-card,.wpum-profile-card{background:#fff!important;border-radius:14px!important;border:1px solid #e8ede5!important;padding:28px 32px!important;box-shadow:0 2px 16px rgba(0,0,0,.04)!important;margin-bottom:20px!important}
.wpum-user-name,.wpum-profile-name{font-size:1.2rem!important;font-weight:700!important;color:#1c2b1a!important;font-family:'DM Sans',sans-serif!important}
.wpum-user-meta,.wpum-profile-meta{font-size:.82rem!important;color:#6b7d63!important}
.wpum-user-description,.wpum-profile-description{font-size:.9rem!important;color:#4a5c44!important;line-height:1.65!important}
.wpum-field-label{font-size:11px!important;font-weight:700!important;color:#6b7d63!important;text-transform:uppercase!important;letter-spacing:.08em!important}
.wpum-field-value{font-size:.9rem!important;color:#1c2b1a!important}
.wpum-profile-fields{background:#fff!important;border-radius:14px!important;border:1px solid #e8ede5!important;padding:24px 32px!important;box-shadow:0 2px 16px rgba(0,0,0,.04)!important}
@media(max-width:768px){.acct-injected-header,.acct-form-wrap{padding-left:24px;padding-right:24px}.acct-injected-nav{padding-left:24px}.acct-injected-header{flex-direction:column;align-items:flex-start}.acct-form-wrap{max-width:100%}}
</style>
<script>
(function() {
  function injectProfileHeader() {
    var site = document.querySelector('.site-content, .ast-container');
    if (!site || document.querySelector('.acct-injected-header')) return;
    var logoutLink = document.querySelector('a[href*="action=logout"]');
    var logoutHref = logoutLink ? logoutLink.href : '<?php echo esc_js($logout_url); ?>';

    var headerEl = document.createElement('div');
    headerEl.className = 'acct-injected-header';
    headerEl.innerHTML =
      '<div class="acct-header-left">'
      + '<div class="acct-brand"><div class="acct-brand-mark"><svg viewBox="0 0 24 24"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg></div><span class="acct-brand-name">20m Run</span></div>'
      + '<div class="acct-sep"></div>'
      + '<div><p class="acct-header-title">My Account</p><p class="acct-header-sub">Manage your profile and settings</p></div>'
      + '</div>'
      + '<div class="acct-header-right">'
      + '<a class="acct-portal-btn" href="/my-portals/"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>My Portals</a>'
      + '<a class="acct-logout-btn" href="' + logoutHref + '"><svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>Sign out</a>'
      + '</div>';

    var navEl = document.createElement('div');
    navEl.className = 'acct-injected-nav';
    navEl.innerHTML =
      '<a href="/account/settings">Settings</a>'
      + '<a href="/account/password">Password</a>'
      + '<a href="/profile/" class="acct-active">View Profile</a>'
      + '<a href="/my-portals/">My Portals</a>';

    var formWrap = document.createElement('div');
    formWrap.className = 'acct-form-wrap';
    while (site.firstChild) formWrap.appendChild(site.firstChild);
    site.innerHTML = '';
    site.appendChild(headerEl);
    site.appendChild(navEl);
    site.appendChild(formWrap);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', injectProfileHeader);
  } else {
    injectProfileHeader();
  }
})();
</script>
    <?php
});
// Allow only one participation service in cart at a time
add_filter('woocommerce_add_to_cart_validation', 'mrun_only_one_service_in_cart', 10, 3);

function mrun_only_one_service_in_cart($passed, $product_id, $quantity) {
    if (function_exists('WC') && WC()->cart) {
        WC()->cart->empty_cart();
    }

    return $passed;
}
// Assign Individual Runner role only for Individual product ID 2620
add_action('woocommerce_order_status_processing', 'mrun_assign_individual_role_for_product_2620', 20);

function mrun_assign_individual_role_for_product_2620($order_id) {
    if (!$order_id) {
        return;
    }

    $order = wc_get_order($order_id);

    if (!$order) {
        return;
    }

    $user_id = $order->get_user_id();

    if (!$user_id) {
        return;
    }

    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();

        if ((int) $product_id === 2620) {
            $user = new WP_User($user_id);
            $user->add_role('individual_runner');
            break;
        }
    }
}