<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL); ?>


<?php include 'header.php'; ?>

<?php
$servername = "localhost";
$port = 13306;
$username = "FSST";
$password = "L9wUNZZ9Qkbt";
$db = "FSST";

// Verbindung aufbauen
$conn = mysqli_connect($servername, $username, $password, $db);

if (!$conn)
{
    die("Datenbankfehler"); // kein Echo/Debug im Produktivcode
    echo "Fehler";
}
else {
    echo "erfolgreich";
}
?>


<?php include 'footer.php'; ?>