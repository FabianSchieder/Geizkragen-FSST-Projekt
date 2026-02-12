<?php
session_start();

/* Alle Session-Variablen löschen */
$_SESSION = [];

/* Session-Cookie löschen (wichtig!) */
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

/* Session zerstören */
session_destroy();

/* Optional: Remember-Me Cookie löschen (falls vorhanden)
setcookie("remember_token", "", time() - 3600, "/");
*/

header("Location: login.php");
exit();

