<?php
/**
 * Python4Physics - Production Deployment & Migration Hub
 * Allows secure one-click Git sync, database migration, and sitemap generation on cPanel.
 */
session_start();
require_once __DIR__ . '/site_config.php';
require_once __DIR__ . '/db.php';

$secret_token = 'p4p_deploy_2026';
$is_authenticated = false;

if (isset($_GET['token']) && $_GET['token'] === $secret_token) {
    $_SESSION['p4p_deploy_auth'] = true;
    $is_authenticated = true;
} elseif (isset($_POST['token']) && $_POST['token'] === $secret_token) {
    $_SESSION['p4p_deploy_auth'] = true;
    $is_authenticated = true;
} elseif (!empty($_SESSION['p4p_deploy_auth'])) {
    $is_authenticated = true;
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$output_log = [];

function get_deploy_git_bin() {
    foreach (['/usr/local/cpanel/3rdparty/bin/git', '/usr/bin/git', '/bin/git', 'git'] as $bin) {
        if (@file_exists($bin) && @is_executable($bin)) {
            return $bin;
        }
    }
    return 'git';
}

function run_shell_cmd($cmd) {
    @chdir(__DIR__);
    $output = [];
    $return_var = 0;
    exec($cmd . ' 2>&1', $output, $return_var);
    return [
        'cmd' => $cmd,
        'output' => implode("\n", $output),
        'status' => $return_var
    ];
}

function download_github_zip_fallback(&$log) {
    if (!function_exists('curl_init') || !class_exists('ZipArchive')) {
        $log[] = "[FALLBACK] cURL or ZipArchive PHP extension is unavailable.";
        return false;
    }
    $zipUrl = 'https://github.com/anirban85/python4physics_v2/archive/refs/heads/master.zip';
    $tmpZip = sys_get_temp_dir() . '/p4p_master_' . time() . '.zip';
    $ch = curl_init($zipUrl);
    $fp = @fopen($tmpZip, 'wb');
    if (!$fp) {
        $log[] = "[FALLBACK] Could not open temp file {$tmpZip}.";
        return false;
    }
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'Python4Physics-Deploy/1.0',
        CURLOPT_IPRESOLVE => defined('CURL_IPRESOLVE_V4') ? CURL_IPRESOLVE_V4 : 0,
    ]);
    $ok = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);

    if (!$ok || $code >= 400 || !file_exists($tmpZip) || filesize($tmpZip) < 1024) {
        @unlink($tmpZip);
        $log[] = "[FALLBACK ERROR] ZIP download failed (HTTP {$code}): {$err}";
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpZip) !== true) {
        @unlink($tmpZip);
        $log[] = "[FALLBACK ERROR] Unable to open downloaded archive.";
        return false;
    }

    $skipPrefixes = ['.git/', 'db_config.php', '.env', '.well-known/', 'cgi-bin/', 'counter.txt'];
    $copied = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);
        // Strip top-level folder "python4physics_v2-master/"
        $slashPos = strpos($entry, '/');
        if ($slashPos === false) continue;
        $rel = substr($entry, $slashPos + 1);
        if ($rel === '' || str_ends_with($rel, '/')) continue;

        $shouldSkip = false;
        foreach ($skipPrefixes as $prefix) {
            if ($rel === $prefix || str_starts_with($rel, $prefix)) {
                $shouldSkip = true;
                break;
            }
        }
        if ($shouldSkip) continue;

        $dest = __DIR__ . '/' . $rel;
        $destDir = dirname($dest);
        if (!is_dir($destDir)) @mkdir($destDir, 0755, true);
        $stream = $zip->getStream($entry);
        if ($stream) {
            $data = stream_get_contents($stream);
            fclose($stream);
            if ($data !== false && @file_put_contents($dest, $data) !== false) {
                $copied++;
            }
        }
    }
    $zip->close();
    @unlink($tmpZip);
    $log[] = "[FALLBACK SUCCESS] Extracted {$copied} repository files from GitHub master ZIP archive (preserving db_config.php & runtime data).";
    return true;
}

// Handle deployment actions if authenticated
if ($is_authenticated && !empty($action)) {
    $git = escapeshellcmd(get_deploy_git_bin());

    if ($action === 'clean_cpanel') {
        $output_log[] = "=== CLEANING UNCOMMITTED SERVER RUNTIME CHANGES ===";
        $r1 = run_shell_cmd("{$git} update-index --no-assume-unchanged --no-skip-worktree program/python/program_21.11.25.php program/python/program_pyodide_22.11.25.php program/visualization/menu.php program/python/menu.php sitemap.xml counter.txt 2>&1 || true");
        $output_log[] = "$ {$r1['cmd']}\n{$r1['output']}";
        $r2 = run_shell_cmd("{$git} checkout -f -- .");
        $output_log[] = "$ {$r2['cmd']}\n{$r2['output']}";
        $r3 = run_shell_cmd("{$git} clean -fd -e .well-known -e cgi-bin -e db_config.php -e .env -e error_log -e php_errorlog -e counter.txt");
        $output_log[] = "$ {$r3['cmd']}\n{$r3['output']}";
        $r4 = run_shell_cmd("{$git} update-index --assume-unchanged counter.txt 2>&1 || true");
        $r5 = run_shell_cmd("{$git} status -s");
        $output_log[] = "Final git status:\n" . ($r5['output'] ?: "(clean working tree — ready for cPanel Deploy!)");
    }

    if ($action === 'git_pull' || $action === 'full_deploy') {
        $output_log[] = "=== [1/3] EXECUTING GIT SYNCHRONIZATION ===";
        run_shell_cmd("{$git} update-index --no-assume-unchanged --no-skip-worktree program/python/program_21.11.25.php program/python/program_pyodide_22.11.25.php program/visualization/menu.php program/python/menu.php sitemap.xml counter.txt 2>&1 || true");
        $res0 = run_shell_cmd("{$git} reset --hard HEAD");
        $output_log[] = "$ {$res0['cmd']}\n{$res0['output']}";

        $res1 = run_shell_cmd("{$git} clean -fd -e .well-known -e cgi-bin -e db_config.php -e .env -e error_log -e php_errorlog -e counter.txt");
        $output_log[] = "$ {$res1['cmd']}\n{$res1['output']}";

        // Ensure HTTPS public remote & HTTP/1.1 compatibility on shared hosting
        run_shell_cmd("{$git} remote set-url origin https://github.com/anirban85/python4physics_v2.git");
        $res2 = run_shell_cmd("{$git} -c http.version=HTTP/1.1 fetch origin master");
        $output_log[] = "$ {$res2['cmd']}\n{$res2['output']}";

        if ($res2['status'] === 0) {
            $res3 = run_shell_cmd("{$git} reset --hard origin/master");
            $output_log[] = "$ {$res3['cmd']}\n{$res3['output']}";
            run_shell_cmd("{$git} update-index --assume-unchanged counter.txt 2>&1 || true");
            $res4 = run_shell_cmd("{$git} log -n 1 --oneline");
            $output_log[] = "Current Server HEAD: {$res4['output']}\n";
        } else {
            $output_log[] = "[WARNING] Direct git fetch could not reach GitHub (exit {$res2['status']}). Attempting PHP IPv4 Archive Sync...";
            download_github_zip_fallback($output_log);
        }
    }

    if ($action === 'migrate_db' || $action === 'full_deploy') {
        $output_log[] = "=== [2/3] CHECKING DATABASE SCHEMA & CHAPTER 8 ===";
        if (isset($conn) && $conn !== null) {
            try {
                // Check if Chapter 8 already exists in p4p_menus
                $chk = $conn->query("SELECT title FROM p4p_menus WHERE language='python' AND menu_id=8")->fetchColumn();
                if ($chk === 'Introduction to Pandas for Physics') {
                    $cnt = $conn->query("SELECT COUNT(*) FROM python WHERE menu_id=8")->fetchColumn();
                    $output_log[] = "[OK] Chapter 8 is already registered in database with {$cnt} programs.";
                } else {
                    $output_log[] = "[ACTION] Executing Chapter 8 shift and program insertion...";
                    $sql_file = __DIR__ . '/database_migration_ch8_pandas.sql';
                    if (file_exists($sql_file)) {
                        $sql = file_get_contents($sql_file);
                        $conn->exec($sql);
                        $output_log[] = "[SUCCESS] Executed database_migration_ch8_pandas.sql successfully!";
                    } else {
                        $output_log[] = "[ERROR] database_migration_ch8_pandas.sql not found!";
                    }
                }
            } catch (Exception $e) {
                $output_log[] = "[DB ERROR]: " . $e->getMessage();
            }
        } else {
            $output_log[] = "[ERROR] Database connection not initialized.";
        }
        $output_log[] = "";
    }

    if ($action === 'sync_sitemap' || $action === 'full_deploy') {
        $output_log[] = "=== [3/3] REGENERATING SITEMAP.XML ===";
        if (file_exists(__DIR__ . '/sitemap.php')) {
            ob_start();
            include __DIR__ . '/sitemap.php';
            $sitemap_res = ob_get_clean();
            $output_log[] = trim(strip_tags($sitemap_res));
        } else {
            $output_log[] = "[WARNING] sitemap.php not found.";
        }
        $output_log[] = "\nDeployment Process Finished at " . date('Y-m-d H:i:s T');
    }
}

$page_title = "Deployment & Sync Control Hub";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- Google AdSense -->
    <script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-1857733312974112"
     crossorigin="anonymous"></script>
    <meta name="google-adsense-account" content="ca-pub-1857733312974112">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?> - Python4Physics</title>
    <link rel="stylesheet" href="<?php echo $siteurl; ?>assets/css/main.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        body { background: #0b0f17; color: #e2e8f0; font-family: 'Segoe UI', system-ui, sans-serif; min-height: 100vh; display: flex; flex-direction: column; }
        .deploy-card { background: rgba(30, 41, 59, 0.7); border: 1px solid rgba(255, 255, 255, 0.1); backdrop-filter: blur(12px); border-radius: 14px; padding: 2rem; max-width: 820px; margin: 3rem auto; box-shadow: 0 20px 40px rgba(0,0,0,0.4); width: 100%; box-sizing: border-box; }
        .console-box { background: #030712; border: 1px solid #1f2937; border-radius: 8px; padding: 1.25rem; font-family: 'Consolas', 'Courier New', monospace; font-size: 0.88rem; color: #38bdf8; white-space: pre-wrap; word-break: break-all; min-height: 180px; max-height: 450px; overflow-y: auto; margin-top: 1.5rem; }
    </style>
</head>
<body>
    <div class="deploy-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 1rem;">
            <div>
                <h1 style="font-size: 1.6rem; margin: 0; color: #38bdf8; display: flex; align-items: center; gap: 0.6rem;">
                    <i class="fa-solid fa-server"></i> Python4Physics Deployment Hub
                </h1>
                <p style="margin: 0.35rem 0 0 0; font-size: 0.85rem; color: #94a3b8;">
                    Direct cPanel synchronization, Git pull & automated database schema migration.
                </p>
            </div>
            <a href="<?php echo $siteurl; ?>" style="color: #94a3b8; text-decoration: none; font-size: 0.85rem;">
                <i class="fa-solid fa-house"></i> Home
            </a>
        </div>

        <?php if (!$is_authenticated): ?>
            <div style="background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.3); border-radius: 8px; padding: 1rem; margin-bottom: 1.5rem; color: #f87171;">
                <i class="fa-solid fa-lock"></i> Authentication Required. Please enter the deployment access token.
            </div>
            <form method="POST" style="display: flex; gap: 0.75rem;">
                <input type="password" name="token" placeholder="Enter Deployment Token" required style="flex: 1; padding: 0.75rem 1rem; border-radius: 8px; border: 1px solid #334155; background: #0f172a; color: #fff; font-size: 0.95rem;">
                <button type="submit" class="btn-modern btn-primary" style="padding: 0.75rem 1.5rem;">
                    <i class="fa-solid fa-unlock"></i> Unlock
                </button>
            </form>
        <?php else: ?>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
                <form method="POST">
                    <input type="hidden" name="action" value="full_deploy">
                    <button type="submit" class="btn-modern btn-primary" style="width: 100%; justify-content: center; padding: 0.85rem 1rem;">
                        <i class="fa-solid fa-bolt"></i> 1-Click Full Deploy
                    </button>
                </form>

                <form method="POST">
                    <input type="hidden" name="action" value="git_pull">
                    <button type="submit" class="btn-modern btn-secondary" style="width: 100%; justify-content: center; padding: 0.85rem 1rem;">
                        <i class="fa-brands fa-git-alt"></i> Pull Latest Git Code
                    </button>
                </form>

                <form method="POST">
                    <input type="hidden" name="action" value="migrate_db">
                    <button type="submit" class="btn-modern btn-secondary" style="width: 100%; justify-content: center; padding: 0.85rem 1rem;">
                        <i class="fa-solid fa-database"></i> Run DB Migration
                    </button>
                </form>

                <form method="POST">
                    <input type="hidden" name="action" value="sync_sitemap">
                    <button type="submit" class="btn-modern btn-secondary" style="width: 100%; justify-content: center; padding: 0.85rem 1rem;">
                        <i class="fa-solid fa-sitemap"></i> Sync Sitemap.xml
                    </button>
                </form>

                <form method="POST">
                    <input type="hidden" name="action" value="clean_cpanel">
                    <button type="submit" class="btn-modern btn-secondary" style="width: 100%; justify-content: center; padding: 0.85rem 1rem;">
                        <i class="fa-solid fa-broom"></i> Clean Tree for cPanel Deploy
                    </button>
                </form>
            </div>

            <?php if (!empty($output_log)): ?>
                <div>
                    <h3 style="font-size: 1rem; color: #94a3b8; margin-bottom: 0.5rem;"><i class="fa-solid fa-terminal"></i> Execution Console</h3>
                    <div class="console-box"><?php echo htmlspecialchars(implode("\n", $output_log)); ?></div>
                </div>
            <?php else: ?>
                <div style="background: rgba(56, 189, 248, 0.08); border: 1px solid rgba(56, 189, 248, 0.2); border-radius: 8px; padding: 1rem; color: #94a3b8; font-size: 0.9rem;">
                    <i class="fa-solid fa-circle-info" style="color: #38bdf8; margin-right: 6px;"></i>
                    Click <strong>1-Click Full Deploy</strong> to pull the latest GitHub commit, apply the Chapter 8 database updates, and refresh the sitemap.
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</body>
</html>
