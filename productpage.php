<?php include 'header.php'; ?>

<?php
// login.php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

// 1) DB-Verbindung (einmal)
$servername = "localhost";
$port = 3306;
$username = "FSST";
$password = "L9wUNZZ9Qkbt";
$db = "FSST";

$conn = mysqli_connect($servername, $username, $password, $db, $port);
if (!$conn)
{
    http_response_code(500);
    die("Datenbankfehler");
}
?>

<?php
$productId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
?>

<?php if ($productId <= 0): ?>
    <section class="product-section">
        <h2>Produkt nicht gefunden</h2>
        <p>Bitte eine gueltige Produkt-ID mitgeben.</p>
    </section>
<?php else: ?>
    <?php
    $stmt = $conn->prepare("
    SELECT 
        a.name,
        a.unit,
        a.dataType,
        pa.valueString,
        pa.valueNumber,
        pa.valueBool,
        p.model,
        p.description,
        p.imagePath
    FROM products p

    INNER JOIN categoryAttributes ca
        ON p.categoryID = ca.categoryID

    INNER JOIN attributes a
        ON ca.attributeID = a.attributeID

    LEFT JOIN productAttributes pa
        ON pa.productID = p.productID
        AND pa.attributeID = a.attributeID

    WHERE p.productID = ?

    ORDER BY a.attributeID
");


    $stmt->bind_param("i", $productId);
    $stmt->execute();

    $result = $stmt->get_result();
    $product = $result->fetch_assoc();
    ?>

    <div class="product-wrapper">
        <!-- LINKER BEREICH – BILD -->
        <div class="product-left">
            <div class="product-image-box">
                <img
                        src="<?= isset($product['imagePath']) ? $product['imagePath'] : 'assets/images/placeholder.png' ?>"
                        alt="<?= htmlspecialchars($product['model'] ?? 'Produktbild') ?>">
            </div>
        </div>

        <!-- RECHTER BEREICH – DETAILS -->
        <div class="product-right">

            <h1 class="product-title">
                <?= htmlspecialchars($product['model'] ?? 'Produkt') ?>
            </h1>

            <div class="product-specs">

                <div class="product-desc">
                    <?= htmlspecialchars($product['description']) ?>
                </div>


                <?php
                while ($row = $result->fetch_assoc()) {

                    echo "<p><strong>{$row['name']}:</strong> ";

                        if (!empty($row['valueString'])) echo $row['valueString'];
                        if (!empty($row['valueNumber'])) echo $row['valueNumber'] . " " . $row['unit'];
                        if (!is_null($row['valueBool'])) echo $row['valueBool'] ? "Ja" : "Nein";

                        echo "</p>";
                    }
                    ?>
            </div>
        </div>
    </div>


    <?php $stmt->close(); ?>
<?php endif; ?>



<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <link rel="stylesheet" href="assets/css/productpage.css">
</head>

<?php include 'footer.php'; ?>