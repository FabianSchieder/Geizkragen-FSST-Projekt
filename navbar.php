<?php
$currentPage = basename($_SERVER['PHP_SELF']);
?>

<nav class="navbar">
    <ul>
        <input type="text" name="q" placeholder="Produkt Suchen..." required>
        <button type="submit">Suchen</button>
        <li class="<?= $currentPage === 'index.php' ? 'active' : '' ?>">
            <a href="index.php">Wunschliste</a>
        </li>
        <li class="<?= $currentPage === 'produkte.php' ? 'active' : '' ?>">
            <a href="produkte.php">Wahrenkorb</a>
        </li>
        <li class="<?= $currentPage === 'kontakt.php' ? 'active' : '' ?>">
            <a href="kontakt.php">Account</a>
        </li>
    </ul>
</nav>

