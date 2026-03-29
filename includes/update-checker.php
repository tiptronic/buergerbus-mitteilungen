<?php
/**
 * Plugin Update Checker (PUC): Updates von GitHub Releases o. Ä.
 *
 * Standard-Repo: BB_MITTEILUNG_GITHUB_REPO_URL in der Haupt-Plugin-Datei.
 * Optional überschreiben:
 *   define( 'BB_MITTEILUNG_GITHUB_REPO', 'https://github.com/…/' );
 * Leeres Repo abschalten: Filter bb_mitteilung_github_update_repo auf ''.
 * Optional privates Repo:
 *   define( 'BB_MITTEILUNG_GITHUB_TOKEN', 'ghp_…' );
 *
 * Filter: bb_mitteilung_github_update_repo, bb_mitteilung_github_update_branch,
 *         bb_mitteilung_github_use_release_assets, bb_mitteilung_github_auth_token
 *
 * Releases: Auf GitHub ein Release anlegen, als Asset eine Plugin-ZIP hängen
 * (Ordner in der ZIP muss buergerbus-mitteilungen/ heißen).
 *
 * @package buergerbus_mitteilungen
 */

if (! defined('ABSPATH')) {
    exit;
}

add_action('plugins_loaded', 'bb_mitteilung_init_update_checker', 5);

/**
 * Registriert PUC, sofern Repo-URL gesetzt und Bibliothek vorhanden ist.
 */
function bb_mitteilung_init_update_checker(): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $repo = '';
    if (defined('BB_MITTEILUNG_GITHUB_REPO')) {
        $repo = (string) BB_MITTEILUNG_GITHUB_REPO;
    } elseif (defined('BB_MITTEILUNG_GITHUB_REPO_URL')) {
        $repo = (string) BB_MITTEILUNG_GITHUB_REPO_URL;
    }
    $repo = apply_filters('bb_mitteilung_github_update_repo', $repo);
    $repo = is_string($repo) ? trim($repo) : '';
    if ($repo === '') {
        return;
    }

    $puc_file = bb_mitteilung_plugin_dir() . '/plugin-update-checker/plugin-update-checker.php';
    if (! is_readable($puc_file)) {
        return;
    }

    require_once $puc_file;

    $checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
        $repo,
        BB_MITTEILUNG_PLUGIN_FILE,
        'buergerbus-mitteilungen'
    );

    $branch = apply_filters('bb_mitteilung_github_update_branch', '');
    if (is_string($branch) && $branch !== '') {
        $checker->setBranch($branch);
    }

    $use_assets = apply_filters('bb_mitteilung_github_use_release_assets', true);
    if ($use_assets) {
        $api = $checker->getVcsApi();
        if ($api !== null && method_exists($api, 'enableReleaseAssets')) {
            $api->enableReleaseAssets('/\\.zip($|[?&#])/i');
        }
    }

    $token = '';
    if (defined('BB_MITTEILUNG_GITHUB_TOKEN')) {
        $token = (string) BB_MITTEILUNG_GITHUB_TOKEN;
    }
    $token = apply_filters('bb_mitteilung_github_auth_token', $token);
    if (is_string($token) && $token !== '') {
        $checker->setAuthentication($token);
    }
}
