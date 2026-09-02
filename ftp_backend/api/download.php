<?php
require_once __DIR__ . '/../config.php';

// Helpers for recursive folder download
function addDirToZipSFTP($sftp, $remoteDir, $zip, $localDir, &$tempZipFiles) {
    $sftpResId = is_resource($sftp) ? (int)$sftp : spl_object_id($sftp);
    $sftpPath  = "ssh2.sftp://{$sftpResId}{$remoteDir}";
    $dir = @opendir($sftpPath);
    if (!$dir) return;
    while (($file = readdir($dir)) !== false) {
        if ($file === '.' || $file === '..') continue;
        $remoteItem = rtrim($remoteDir, '/') . '/' . $file;
        $localItem = $localDir === '' ? $file : $localDir . '/' . $file;
        $stat = @ssh2_sftp_stat($sftp, $remoteItem);
        if ($stat && ($stat['mode'] & 0040000) === 0040000) {
            $zip->addEmptyDir($localItem);
            addDirToZipSFTP($sftp, $remoteItem, $zip, $localItem, $tempZipFiles);
        } else {
            $tmpFile = tempnam(sys_get_temp_dir(), 'nex_dl_');
            $stream = @fopen("ssh2.sftp://{$sftpResId}{$remoteItem}", 'r');
            if ($stream) {
                $local = fopen($tmpFile, 'w');
                while (!feof($stream)) fwrite($local, fread($stream, 8192));
                fclose($stream); fclose($local);
                $zip->addFile($tmpFile, $localItem);
                $tempZipFiles[] = $tmpFile;
            }
        }
    }
    closedir($dir);
}

function addDirToZipFTP($conn, $remoteDir, $zip, $localDir, &$tempZipFiles) {
    $items = @ftp_nlist($conn, $remoteDir);
    if (!is_array($items)) return;
    foreach ($items as $item) {
        $basename = basename($item);
        if ($basename === '.' || $basename === '..') continue;
        $remoteItem = rtrim($remoteDir, '/') . '/' . $basename;
        $localItem = $localDir === '' ? $basename : $localDir . '/' . $basename;
        
        $originalDir = @ftp_pwd($conn);
        if (@ftp_chdir($conn, $remoteItem)) {
            @ftp_chdir($conn, $originalDir);
            $zip->addEmptyDir($localItem);
            addDirToZipFTP($conn, $remoteItem, $zip, $localItem, $tempZipFiles);
        } else {
            $tmpFile = tempnam(sys_get_temp_dir(), 'nex_dl_');
            if (@ftp_get($conn, $tmpFile, $remoteItem, FTP_BINARY)) {
                $zip->addFile($tmpFile, $localItem);
                $tempZipFiles[] = $tmpFile;
            }
        }
    }
}

$data = getInput();
if (empty($data['sessionId']) && !empty($_GET['sessionId'])) {
    $data = $_GET;
}

$sessionId = $data['sessionId'] ?? '';
$remotePath = $data['remotePath'] ?? '/';
$remoteName = $data['remoteName'] ?? '';
$isDirectory = !empty($data['isDirectory']) && ($data['isDirectory'] === true || $data['isDirectory'] === 'true' || $data['isDirectory'] == 1);

// Support for full 'path' parameter (used by Gallery)
if (!empty($data['path'])) {
    $parts = explode('/', ltrim($data['path'], '/'));
    $remoteName = array_pop($parts);
    $remotePath = '/' . implode('/', $parts);
}

if (empty($sessionId) || empty($remoteName)) sendError('Session ID and remote name are required');
$session = loadSession($sessionId);
if (!$session) sendError('Invalid or expired session', 401);

$password = decryptPassword($session['password']);
$tempFile = tempnam(sys_get_temp_dir(), 'nexusdl_');
$tempZipFiles = []; // Track files inside the zip

$inline = !empty($data['inline']) && $data['inline'] == '1';

try {
    // If it's a directory, prepare zip
    if ($isDirectory) {
        set_time_limit(0); // Folders can take a long time
        if (file_exists($tempFile)) unlink($tempFile);
        $tempFile = tempnam(sys_get_temp_dir(), 'nexusdl_zip_') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            sendError('Failed to create zip archive');
        }
        $targetRemoteDir = rtrim($remotePath, '/') . '/' . $remoteName;
    }

    if ($session['type'] === 'sftp') {
        $connection = ssh2_connect($session['host'], $session['port']);
        ssh2_auth_password($connection, $session['username'], $password);
        $sftp = ssh2_sftp($connection);
        $sftpResId = is_resource($sftp) ? (int)$sftp : spl_object_id($sftp);

        if ($isDirectory) {
            $zip->addEmptyDir($remoteName);
            addDirToZipSFTP($sftp, $targetRemoteDir, $zip, $remoteName, $tempZipFiles);
            $zip->close();
            $remoteName .= '.zip';
            $inline = false;
        } else {
            $normalBase = '/' . trim($remotePath, '/');
            $remoteFile = $normalBase . '/' . ltrim($remoteName, '/');
            $stream = @fopen("ssh2.sftp://{$sftpResId}{$remoteFile}", 'r');
            if (!$stream) sendError('Impossible d\'ouvrir le fichier distant');
            $local = fopen($tempFile, 'w');
            while (!feof($stream)) fwrite($local, fread($stream, CHUNK_SIZE));
            fclose($stream); fclose($local);
        }
    } else {
        $timeout = 30;
        if ($session['type'] === 'ftps' || $session['type'] === 'ftpse') $conn = @ftp_ssl_connect($session['host'], $session['port'], $timeout);
        else $conn = @ftp_connect($session['host'], $session['port'], $timeout);
        
        if (!$conn || !@ftp_login($conn, $session['username'], $password)) sendError('Failed to connect for download');
        
        // Tentative standard
        @ftp_pasv($conn, $session['passive'] ?? true);
        
        if ($isDirectory) {
            $zip->addEmptyDir($remoteName);
            addDirToZipFTP($conn, $targetRemoteDir, $zip, $remoteName, $tempZipFiles);
            $zip->close();
            @ftp_close($conn);
            $remoteName .= '.zip';
            $inline = false;
        } else {
            @ftp_chdir($conn, $remotePath);
            $success = @ftp_get($conn, $tempFile, $remoteName, FTP_BINARY);
            @ftp_close($conn);
            
            // Fallback cURL
            if (!$success) {
                $maxRetries = 3;
                $success = false;
                $curlError = '';
                $temp = fopen($tempFile, 'w+');

                for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
                    $ch = curl_init();
                    
                    // INDISPENSABLE : vider et rembobiner le fichier temporaire
                    ftruncate($temp, 0);
                    rewind($temp);
                    
                    $protocol = ($session['type'] === 'ftps' || $session['type'] === 'ftpse') ? 'ftps://' : 'ftp://';
                    $url = $protocol . $session['host'] . ":" . $session['port'] . '/' . ltrim($remotePath, '/') . '/' . rawurlencode($remoteName);
                    
                    curl_setopt($ch, CURLOPT_URL, $url);
                    curl_setopt($ch, CURLOPT_USERPWD, $session['username'] . ":" . $password);
                    curl_setopt($ch, CURLOPT_FILE, $temp);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 30); // 30 sec timeout for downloading
                    
                    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
                    curl_setopt($ch, CURLOPT_FTP_USE_EPSV, false);
                    curl_setopt($ch, CURLOPT_FTP_USE_EPRT, false);
                    curl_setopt($ch, CURLOPT_FTP_SKIP_PASV_IP, true);
                    
                    if ($session['type'] === 'ftps' || $session['type'] === 'ftpse') {
                        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                    }
                    
                    $success = curl_exec($ch);
                    $curlError = curl_error($ch);
                    $errno = curl_errno($ch);
                    curl_close($ch);
                    
                    if ($errno === 0) {
                        break; // Success!
                    }
                    usleep(500000);
                }
                fclose($temp);
            }
            
            if (!$success) sendError('Failed to download file');
        }
    }
    
    // Cleanup temporary files added to the zip
    foreach ($tempZipFiles as $tmp) {
        if (file_exists($tmp)) @unlink($tmp);
    }
    
    $mime = 'application/octet-stream';
    if ($inline) {
        $ext = strtolower(pathinfo($remoteName, PATHINFO_EXTENSION));
        $mimes = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','svg'=>'image/svg+xml','webp'=>'image/webp'];
        if (isset($mimes[$ext])) $mime = $mimes[$ext];
    } else if ($isDirectory) {
        $mime = 'application/zip';
    }
    
    header('Content-Type: ' . $mime);
    if (!$inline) {
        header('Content-Disposition: attachment; filename="' . $remoteName . '"');
    } else {
        header('Content-Disposition: inline; filename="' . $remoteName . '"');
    }
    header('Content-Length: ' . filesize($tempFile));
    header('Cache-Control: no-cache');
    readfile($tempFile);
    @unlink($tempFile);
    exit;
} catch (Exception $e) {
    if (file_exists($tempFile)) @unlink($tempFile);
    foreach ($tempZipFiles as $tmp) {
        if (file_exists($tmp)) @unlink($tmp);
    }
    sendError('Download failed: ' . $e->getMessage(), 500);
}
?>
