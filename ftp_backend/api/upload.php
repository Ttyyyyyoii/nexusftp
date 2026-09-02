<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
require_once __DIR__ . '/../config.php';
$sessionId = $_POST['sessionId'] ?? '';
$remotePath = $_POST['remotePath'] ?? '/';
$remoteName = $_POST['remoteName'] ?? '';
if (empty($sessionId)) sendError('Session ID is required');
if (!isset($_FILES['file'])) {
    if (isset($_POST['fileBase64'])) {
        $fileData = base64_decode($_POST['fileBase64']);
        if ($fileData === false) sendError('Invalid base64 payload');
        $tmpFile = tempnam(sys_get_temp_dir(), 'b64_');
        file_put_contents($tmpFile, $fileData);
        $file = [
            'name' => $remoteName,
            'tmp_name' => $tmpFile,
            'size' => strlen($fileData)
        ];
        // Clean up later
        register_shutdown_function(function() use ($tmpFile) { @unlink($tmpFile); });
    } else {
        sendError('No file uploaded');
    }
} else {
    $file = $_FILES['file'];
}

$session = loadSession($sessionId);
if (!$session) sendError('Invalid or expired session', 401);

$remoteName = $remoteName ?: $file['name'];
$password = decryptPassword($session['password']);

try {
    if ($session['type'] === 'sftp') {
        // Connexion SSH robuste avec vérification
        $connection = @ssh2_connect($session['host'], $session['port']);
        if (!$connection) throw new Exception('Connexion SSH impossible vers ' . $session['host'] . ':' . $session['port']);

        if (!@ssh2_auth_password($connection, $session['username'], $password)) {
            throw new Exception('Authentification SSH échouée (login/mot de passe incorrect ?)');
        }

        $sftp = @ssh2_sftp($connection);
        if (!$sftp) throw new Exception('Impossible d\'initialiser le sous-système SFTP');

        $normalizedPath = '/' . trim($remotePath, '/');
        $remoteFile     = rtrim($normalizedPath, '/') . '/' . ltrim($remoteName, '/');

        // Crée le dossier distant si besoin
        @ssh2_sftp_mkdir($sftp, $normalizedPath, 0755, true);

        // Méthode 1 : ssh2_scp_send (plus fiable que le stream wrapper ssh2.sftp://)
        $sent = function_exists('ssh2_scp_send')
            ? @ssh2_scp_send($connection, $file['tmp_name'], $remoteFile, 0644)
            : false;

        if (!$sent) {
            // Méthode 2 : stream wrapper ssh2.sftp:// (fallback)
            $sftpResId = is_resource($sftp) ? (int)$sftp : spl_object_id($sftp);
            $fopenErr  = '';
            set_error_handler(function($no, $str) use (&$fopenErr) { $fopenErr = $str; return true; });
            $stream = fopen("ssh2.sftp://{$sftpResId}{$remoteFile}", 'w');
            restore_error_handler();

            if (!$stream) {
                throw new Exception(
                    "Impossible d'envoyer le fichier '{$remoteFile}'" .
                    ($fopenErr ? " : {$fopenErr}" : ' (vérifiez les permissions sur le serveur)')
                );
            }
            $local = fopen($file['tmp_name'], 'r');
            while (!feof($local)) fwrite($stream, fread($local, CHUNK_SIZE));
            fclose($local);
            fclose($stream);
        }
    } else {
        $timeout = 30;
        $conn = false;
        $maxRetries = 3;
        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            if ($session['type'] === 'ftps' || $session['type'] === 'ftpse') {
                $conn = @ftp_ssl_connect($session['host'], $session['port'], $timeout);
            } else {
                $conn = @ftp_connect($session['host'], $session['port'], $timeout);
            }
            if ($conn && @ftp_login($conn, $session['username'], $password)) break;
            if ($conn) { @ftp_close($conn); $conn = false; }
            if ($attempt < $maxRetries - 1) usleep(200000); // 200ms flat retry
        }
        if (!$conn) sendError('Failed to connect for upload (server may be busy, try again)');
        
        @ftp_pasv($conn, $session['passive'] ?? true);
        
        // Optmisation: on essaie de se rendre directement dans le dossier distant.
        // On ne crée les dossiers que si ftp_chdir échoue (ce qui veut dire qu'ils n'existent pas).
        if (!@ftp_chdir($conn, $remotePath)) {
            $parts = explode('/', trim($remotePath, '/'));
            $current = '';
            foreach ($parts as $part) {
                if (empty($part)) continue;
                $current .= '/' . $part;
                if (!@ftp_chdir($conn, $current)) {
                    @ftp_mkdir($conn, $current);
                    @ftp_chdir($conn, $current);
                }
            }
        }
        
        $success = @ftp_put($conn, $remoteName, $file['tmp_name'], FTP_BINARY);
        @ftp_close($conn);
        
        // Fallback cURL si la methode standard echoue
        if (!$success && function_exists('curl_init')) {
            $localfile = fopen($file['tmp_name'], 'r');
            $maxRetries = 3;
            $success = false;
            $curlError = '';
            
            for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
                $ch = curl_init();
                rewind($localfile);
                
                $protocol = ($session['type'] === 'ftps' || $session['type'] === 'ftpse') ? 'ftps://' : 'ftp://';
                $url = $protocol . $session['host'] . ":" . $session['port'] . '/' . ltrim($remotePath, '/') . '/' . rawurlencode($remoteName);
                
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_USERPWD, $session['username'] . ":" . $password);
                curl_setopt($ch, CURLOPT_UPLOAD, 1);
                curl_setopt($ch, CURLOPT_INFILE, $localfile);
                curl_setopt($ch, CURLOPT_INFILESIZE, filesize($file['tmp_name']));
                curl_setopt($ch, CURLOPT_TIMEOUT, 30);
                curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
                curl_setopt($ch, CURLOPT_FTP_USE_EPSV, false);
                curl_setopt($ch, CURLOPT_FTP_USE_EPRT, false);
                curl_setopt($ch, CURLOPT_FTP_SKIP_PASV_IP, true);
                curl_setopt($ch, CURLOPT_FTP_CREATE_MISSING_DIRS, true);
                
                if ($session['type'] === 'ftps' || $session['type'] === 'ftpse') {
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                }
                
                $curlResult = curl_exec($ch);
                $curlError  = curl_error($ch);
                $errno      = curl_errno($ch);
                curl_close($ch);
                
                if ($errno === 0) { $success = true; break; }
                usleep(500000);
            }
            fclose($localfile);
            if (!$success) sendError('Failed to upload file (cURL fallback failed: ' . $curlError . ')');
        } elseif (!$success) {
            sendError('Failed to upload file (Standard FTP blocked and cURL unavailable)');
        }
    }
    sendSuccess(['message' => 'File uploaded successfully', 'file' => $remoteName, 'size' => $file['size']]);
} catch (Exception $e) {
    sendError('Upload failed: ' . $e->getMessage(), 500);
}
?>
