<?php
require_once __DIR__ . '/../config.php';
$data = getInput();
$sessionId = $data['sessionId'] ?? '';
$path = $data['path'] ?? '/';
$items = $data['items'] ?? [];
$stream = $data['stream'] ?? false;

if (empty($items)) {
    $name = $data['name'] ?? '';
    $isDirectory = $data['isDirectory'] ?? false;
    if (!empty($name)) {
        $items[] = ['name' => $name, 'isDirectory' => $isDirectory];
    }
}

if ($stream) {
    header('Content-Type: text/event-stream', true);
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    while (ob_get_level() > 0) ob_end_flush();
}

function sendStreamProgress($msg, $percent = 0, $deletedCount = 0) {
    global $stream;
    if ($stream) {
        $percentInt = min(100, max(0, round($percent)));
        $payload = [
            'status' => 'progress',
            'message' => $msg,
            'progress' => $deletedCount,
            'percent' => $percentInt
        ];
        echo "data: " . json_encode($payload) . "\n\n";
        echo str_pad('', 4096) . "\n";
        @flush();
    }
}

if (empty($sessionId) || empty($items)) sendError('Session ID and items are required');
$session = loadSession($sessionId);
if (!$session) sendError('Invalid or expired session', 401);

$password = decryptPassword($session['password']);

try {
    $deletedCount = 0;
    $numTopItems = count($items);
    $weightPerTopItem = 100 / max(1, $numTopItems);

    sendStreamProgress("Démarrage de la suppression...", 0, 0);

    if ($session['type'] === 'sftp') {
        $connection = ssh2_connect($session['host'], $session['port']);
        ssh2_auth_password($connection, $session['username'], $password);
        $sftp = ssh2_sftp($connection);

        foreach ($items as $index => $item) {
            $name = $item['name'];
            $isDirectory = $item['isDirectory'] ?? false;
            $fullPath = rtrim($path, '/') . '/' . ltrim($name, '/');
            $startPercent = $index * $weightPerTopItem;
            deleteSFTPDirect($sftp, $fullPath, $isDirectory, $startPercent, $weightPerTopItem, $deletedCount);
        }
    } else {
        $timeout = 30;
        if ($session['type'] === 'ftps' || $session['type'] === 'ftpse') $conn = ftp_ssl_connect($session['host'], $session['port'], $timeout);
        else $conn = ftp_connect($session['host'], $session['port'], $timeout);
        ftp_login($conn, $session['username'], $password);
        ftp_pasv($conn, $session['passive'] ?? true);

        foreach ($items as $index => $item) {
            $name = $item['name'];
            $isDirectory = $item['isDirectory'] ?? false;
            $fullPath = rtrim($path, '/') . '/' . ltrim($name, '/');
            $startPercent = $index * $weightPerTopItem;
            deleteFTPDirect($conn, $fullPath, $isDirectory, $startPercent, $weightPerTopItem, $session, $password, $deletedCount);
        }

        @ftp_close($conn);
    }

    sendStreamProgress("Suppression terminée !", 100, $deletedCount);

    if ($stream) {
        echo "data: " . json_encode(array_merge(['success' => true, 'timestamp' => date('c')], ['message' => 'Items deleted', 'deletedCount' => $deletedCount])) . "\n\n";
        @flush();
    } else {
        sendSuccess(['message' => 'Items deleted', 'deletedCount' => $deletedCount]);
    }
} catch (Exception $e) {
    if ($stream) {
        echo "data: " . json_encode(['success' => false, 'message' => 'Failed to delete: ' . $e->getMessage(), 'timestamp' => date('c')]) . "\n\n";
        @flush();
    } else {
        sendError('Failed to delete: ' . $e->getMessage(), 500);
    }
}

// Execute une commande FTP brute (DELE, RMD, etc) via cURL, en pointant l'URL
// sur la racine du serveur. cURL execute la commande CURLOPT_QUOTE AVANT toute
// autre operation, donc meme si l'URL elle-meme fait ensuite un petit listing de
// la racine, la commande demandee (suppression) a deja ete executee a ce moment-la.
// On reutilise ici les memes options qui ont deja fait leurs preuves pour le
// listing et l'upload dans cet environnement (SKIP_PASV_IP, IPv4, pas d'EPSV/EPRT).
function curlFtpCommand($session, $password, $command) {
    if (!function_exists('curl_init')) {
        return ['success' => false, 'error' => 'cURL non disponible sur ce serveur PHP'];
    }
    $ch = curl_init();
    $protocol = ($session['type'] === 'ftps' || $session['type'] === 'ftpse') ? 'ftps://' : 'ftp://';
    $url = $protocol . $session['host'] . ':' . $session['port'] . '/';

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_USERPWD, $session['username'] . ':' . $password);
    curl_setopt($ch, CURLOPT_QUOTE, [$command]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_FTP_USE_EPSV, false);
    curl_setopt($ch, CURLOPT_FTP_USE_EPRT, false);
    curl_setopt($ch, CURLOPT_FTP_SKIP_PASV_IP, true);

    if ($session['type'] === 'ftps' || $session['type'] === 'ftpse') {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    curl_close($ch);

    return ['success' => ($errno === 0), 'errno' => $errno, 'error' => $error, 'command' => $command];
}

function robust_nlist(&$conn, $path, $session, $password) {
    // cURL en premier (pas ftp_nlist) - deja confirme fiable dans cet environnement.
    if (function_exists('curl_init')) {
        $ch = curl_init();
        $protocol = ($session['type'] === 'ftps' || $session['type'] === 'ftpse') ? 'ftps://' : 'ftp://';
        $url = $protocol . $session['host'] . ":" . $session['port'] . '/' . ltrim($path, '/');
        if (substr($url, -1) !== '/') $url .= '/';

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_USERPWD, $session['username'] . ":" . $password);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'LIST -a'); // Force listing of hidden files like .env
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($ch, CURLOPT_FTP_USE_EPSV, false);
        curl_setopt($ch, CURLOPT_FTP_USE_EPRT, false);
        curl_setopt($ch, CURLOPT_FTP_SKIP_PASV_IP, true);

        if ($session['type'] === 'ftps' || $session['type'] === 'ftpse') {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        }

        $curlOutput = curl_exec($ch);
        curl_close($ch);

        if ($curlOutput !== false) {
            $lines = explode("\n", trim(str_replace("\r", "", $curlOutput)));
            $files = [];
            foreach ($lines as $line) {
                if (empty($line) || preg_match('/^total/', $line)) continue;
                $unixPattern = '/^([\-dlcbsp])([rwxst\-]{9})\s+(\d+)\s+(\S+)\s+(\S+)\s+(\d+)\s+(\w{3}\s+\d+\s+[\d:]+)\s+(.+)$/';
                if (preg_match($unixPattern, $line, $matches)) {
                    $files[] = $matches[8];
                    continue;
                }
                $dosPattern = '/^(\d{2}-\d{2}-\d{2,4}\s+\d{2}:\d{2}\s*[AaPp][Mm])\s+(<DIR>|\d+)\s+(.+)$/';
                if (preg_match($dosPattern, $line, $matches)) {
                    $files[] = trim($matches[3]);
                    continue;
                }
            }
            return $files;
        }
    }

    // Secours si cURL indisponible (on tente d'abord avec -a pour les fichiers cachés)
    $list = @ftp_nlist($conn, "-a " . $path);
    if ($list === false) {
        $list = @ftp_nlist($conn, $path); // Fallback standard si -a n'est pas supporté par le serveur
    }
    if (@ftp_pwd($conn) === false) {
        @ftp_close($conn);
        $conn = ftp_connect($session['host'], $session['port'], 30);
        ftp_login($conn, $session['username'], $password);
        ftp_pasv($conn, $session['passive'] ?? true);
    }
    if ($list !== false && is_array($list)) return $list;

    return false;
}

// Determine si un chemin est un dossier ou un fichier reel.
function isRemoteDirectory($conn, $fullPath) {
    $size = @ftp_size($conn, $fullPath);
    if ($size >= 0) return false;
    $currentPwd = @ftp_pwd($conn);
    $isDir = @ftp_chdir($conn, $fullPath);
    if ($currentPwd) @ftp_chdir($conn, $currentPwd);
    return (bool) $isDir;
}

function deleteFTPDir(&$conn, $path, $session, $password, &$deleteLog) {
    $files = robust_nlist($conn, $path, $session, $password);
    $deleteLog['listings'][$path] = $files;

    if (is_array($files)) {
        foreach ($files as $file) {
            $bn = basename($file);
            if ($bn === '.' || $bn === '..') continue;

            $entryPath = rtrim($path, '/') . '/' . $bn;
            sendStreamProgress("Suppression de $bn...");

            error_clear_last();
            // Chemin absolu direct, plus de chdir prealable.
            $del = @ftp_delete($conn, $entryPath);

            if ($del === false) {
                if (isRemoteDirectory($conn, $entryPath)) {
                    deleteFTPDir($conn, $entryPath, $session, $password, $deleteLog);
                    continue;
                }

                // Fichier reel dont la suppression native a echoue: fallback ftp_raw.
                $raw = @ftp_raw($conn, 'DELE ' . $entryPath);
                $deleteLog['ftp_raw_delete_attempts'][] = $raw;

                $success = false;
                if (is_array($raw) && count($raw) > 0) {
                    $lastLine = end($raw);
                    if (preg_match('/^2\d\d/', $lastLine)) {
                        $success = true;
                    } else {
                        $deleteLog['failures'][] = "Raw DELE failed on '$entryPath': $lastLine";
                    }
                }

                if (!$success) {
                    $reason = "Impossible de supprimer le fichier '$entryPath'";
                    $deleteLog['failures'][] = $reason;
                }
            }
        }
    }

    error_clear_last();
    $rmdir = @ftp_rmdir($conn, $path);
    $deleteLog['ftp_rmdir_absolute_result'][$path] = $rmdir;

    if ($rmdir === false) {
        $raw = @ftp_raw($conn, 'RMD ' . $path);
        $deleteLog['ftp_raw_rmdir_attempts'][$path] = $raw;
        
        if (is_array($raw) && count($raw) > 0) {
            $lastLine = end($raw);
            if (preg_match('/^2\d\d/', $lastLine)) {
                $rmdir = true;
            } else {
                $reason = "Impossible de supprimer le dossier '$path' : $lastLine";
                $deleteLog['failures'][] = $reason;
            }
        }

        if (!$rmdir && empty($deleteLog['failures'])) {
            $reason = "Impossible de supprimer le dossier '$path' (raison inconnue, non vide ?)";
            $deleteLog['failures'][] = $reason;
        }
    }
    return $rmdir;
}

function deleteSFTPDirect($sftp, $fullPath, $isDirectory, $startPercent, $weightPercent, &$deletedCount) {
    if (!$isDirectory) {
        $deletedCount++;
        $bn = basename($fullPath);
        @ssh2_sftp_unlink($sftp, $fullPath);
        $currentP = min(99.9, $startPercent + $weightPercent);
        sendStreamProgress("Suppression de $bn...", $currentP, $deletedCount);
        return;
    }

    $sftpId = is_resource($sftp) ? (int)$sftp : spl_object_id($sftp);
    $dir = @opendir("ssh2.sftp://" . $sftpId . $fullPath);
    $entries = [];
    if ($dir) {
        while (($file = readdir($dir)) !== false) {
            if ($file === '.' || $file === '..') continue;
            $entries[] = $file;
        }
        closedir($dir);
    }

    $count = count($entries);
    if ($count > 0) {
        $subWeight = ($weightPercent * 0.9) / $count;
        foreach ($entries as $i => $file) {
            $subPath = rtrim($fullPath, '/') . '/' . $file;
            $stat = @ssh2_sftp_stat($sftp, $subPath);
            $isSubDir = ($stat && ($stat['mode'] & 0040000));
            $subStart = $startPercent + ($i * $subWeight);
            deleteSFTPDirect($sftp, $subPath, $isSubDir, $subStart, $subWeight, $deletedCount);
        }
    }

    $deletedCount++;
    $bn = basename($fullPath);
    @ssh2_sftp_rmdir($sftp, $fullPath);
    $currentP = min(99.9, $startPercent + $weightPercent);
    sendStreamProgress("Suppression du dossier $bn...", $currentP, $deletedCount);
}

function deleteFTPDirect(&$conn, $fullPath, $isDirectory, $startPercent, $weightPercent, $session, $password, &$deletedCount) {
    if (!$isDirectory) {
        $deletedCount++;
        $bn = basename($fullPath);
        $del = @ftp_delete($conn, $fullPath);
        if (!$del) {
            @ftp_raw($conn, 'DELE ' . $fullPath);
        }
        $currentP = min(99.9, $startPercent + $weightPercent);
        sendStreamProgress("Suppression de $bn...", $currentP, $deletedCount);
        return;
    }

    $subEntries = robust_nlist($conn, $fullPath, $session, $password);
    $entries = [];
    if (is_array($subEntries)) {
        foreach ($subEntries as $entry) {
            $bn = basename($entry);
            if ($bn === '.' || $bn === '..') continue;
            $entries[] = $bn;
        }
    }

    $count = count($entries);
    if ($count > 0) {
        $subWeight = ($weightPercent * 0.9) / $count;
        foreach ($entries as $i => $bn) {
            $subPath = rtrim($fullPath, '/') . '/' . $bn;
            $isSubDir = isRemoteDirectory($conn, $subPath);
            $subStart = $startPercent + ($i * $subWeight);
            deleteFTPDirect($conn, $subPath, $isSubDir, $subStart, $subWeight, $session, $password, $deletedCount);
        }
    }

    $deletedCount++;
    $bn = basename($fullPath);
    $rmdir = @ftp_rmdir($conn, $fullPath);
    if (!$rmdir) {
        @ftp_raw($conn, 'RMD ' . $fullPath);
    }
    $currentP = min(99.9, $startPercent + $weightPercent);
    sendStreamProgress("Suppression du dossier $bn...", $currentP, $deletedCount);
}
?>