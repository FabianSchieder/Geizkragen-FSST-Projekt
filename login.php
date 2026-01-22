<?php include 'header.php'; ?>

<?php
$servername = "127.0.0.1";
$port = 13306;
$username = "FSST";
$password = "L9wUNZZ9Qkbt";
$db = "FSST";

// Verbindung aufbauen
$conn = mysqli_connect($servername, $username, $password, $db, $port);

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