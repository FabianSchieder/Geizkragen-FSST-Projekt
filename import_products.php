<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

$servername = "localhost";
$port = 3306;
$username = "FSST";
$password = "L9wUNZZ9Qkbt";
$db = "FSST";

$conn = mysqli_connect($servername, $username, $password, $db, $port);
if (!$conn) {
    http_response_code(500);
    die("Datenbankfehler");
}

$productName = '';
if (isset($_POST['product_name'])) {
    $productName = trim((string)$_POST['product_name']);
}

$action = isset($_POST['action']) ? (string)$_POST['action'] : 'search';

function normalize_text($text)
{
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9\s-]/', ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return $text;
}

function contains_any($text, $keywords)
{
    foreach ($keywords as $kw) {
        if ($kw !== '' && strpos($text, $kw) !== false) {
            return true;
        }
    }
    return false;
}

function detect_product_type($text)
{
    if (strpos($text, 'iphone') !== false) {
        return 'iphone';
    }
    if (strpos($text, 'ipad') !== false) {
        return 'ipad';
    }
    if (strpos($text, 'macbook') !== false) {
        return 'macbook';
    }
    if (strpos($text, 'airpods') !== false) {
        return 'airpods';
    }
    return 'accessory';
}

function strip_apple_brand($title)
{
    return trim(preg_replace('/^apple\s+/i', '', $title));
}

function extract_model_number($text)
{
    if (preg_match('/(\d{1,3})/', $text, $m)) {
        return (int)$m[1];
    }
    return null;
}

function wikidata_search($query, $limit = 20)
{
    $url = 'https://www.wikidata.org/w/api.php?action=wbsearchentities&search=' . rawurlencode($query)
        . '&language=de&format=json&limit=' . $limit;

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "User-Agent: Geizkragen/1.0\r\n"
        ]
    ]);

    $response = @file_get_contents($url, false, $context);
    if ($response === false) {
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data) || !isset($data['search']) || !is_array($data['search'])) {
        return null;
    }

    return $data['search'];
}

function wikidata_fetch_entity($qid)
{
    $url = 'https://www.wikidata.org/wiki/Special:EntityData/' . rawurlencode($qid) . '.json';
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "User-Agent: Geizkragen/1.0\r\n"
        ]
    ]);

    $response = @file_get_contents($url, false, $context);
    if ($response === false) {
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data) || !isset($data['entities'][$qid])) {
        return null;
    }

    return $data['entities'][$qid];
}

function wikidata_claim_has_entity($entity, $property, $targetId)
{
    if (!isset($entity['claims'][$property]) || !is_array($entity['claims'][$property])) {
        return false;
    }

    foreach ($entity['claims'][$property] as $claim) {
        if (!isset($claim['mainsnak']['datavalue']['value']['id'])) {
            continue;
        }
        if ($claim['mainsnak']['datavalue']['value']['id'] === $targetId) {
            return true;
        }
    }

    return false;
}

function wikidata_entity_is_apple($entity)
{
    $appleId = 'Q312';
    return wikidata_claim_has_entity($entity, 'P176', $appleId)
        || wikidata_claim_has_entity($entity, 'P1716', $appleId);
}

function wikidata_get_label($entity, $lang = 'de')
{
    if (isset($entity['labels'][$lang]['value'])) {
        return (string)$entity['labels'][$lang]['value'];
    }
    if (isset($entity['labels']['en']['value'])) {
        return (string)$entity['labels']['en']['value'];
    }
    return '';
}

function wikidata_get_description($entity, $lang = 'de')
{
    if (isset($entity['descriptions'][$lang]['value'])) {
        return (string)$entity['descriptions'][$lang]['value'];
    }
    if (isset($entity['descriptions']['en']['value'])) {
        return (string)$entity['descriptions']['en']['value'];
    }
    return '';
}

function wikidata_get_image_url($entity)
{
    if (!isset($entity['claims']['P18'][0]['mainsnak']['datavalue']['value'])) {
        return '';
    }
    $file = (string)$entity['claims']['P18'][0]['mainsnak']['datavalue']['value'];
    if ($file === '') {
        return '';
    }
    return 'https://commons.wikimedia.org/wiki/Special:FilePath/' . rawurlencode($file);
}

function find_local_image_path($conn, $brandId, $model)
{
    $model = trim($model);
    if ($model === '') {
        return '';
    }

    $like = '%' . $model . '%';
    $stmt = mysqli_prepare(
        $conn,
        'SELECT imagePath FROM products '
        . 'WHERE brandID = ? AND imagePath IS NOT NULL AND imagePath <> "" '
        . 'AND (model = ? OR model LIKE ?) '
        . 'ORDER BY (model = ?) DESC, (model LIKE ?) DESC '
        . 'LIMIT 1'
    );
    if (!$stmt) {
        return '';
    }

    mysqli_stmt_bind_param($stmt, 'issss', $brandId, $model, $like, $model, $like);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row && !empty($row['imagePath']) ? (string)$row['imagePath'] : '';
}

function product_has_attributes($conn, $productId)
{
    $stmt = mysqli_prepare($conn, 'SELECT 1 FROM productAttributes WHERE productID = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $productId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $has = $res && mysqli_fetch_row($res);
    mysqli_stmt_close($stmt);
    return (bool)$has;
}

function find_template_product_id($conn, $categoryId, $brandId, $model)
{
    $targetNorm = normalize_text($model);
    $targetNum = extract_model_number($model);

    $stmt = mysqli_prepare(
        $conn,
        'SELECT p.productID, p.model, COUNT(pa.attributeID) AS attrCount '
        . 'FROM products p '
        . 'JOIN productAttributes pa ON pa.productID = p.productID '
        . 'WHERE p.categoryID = ? AND p.brandID = ? '
        . 'GROUP BY p.productID, p.model'
    );
    if (!$stmt) {
        return null;
    }

    mysqli_stmt_bind_param($stmt, 'ii', $categoryId, $brandId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $bestId = null;
    $bestScore = -1;

    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $candidateModel = (string)$row['model'];
        $candNorm = normalize_text($candidateModel);
        $candNum = extract_model_number($candidateModel);

        $score = 0;
        if ($targetNum !== null && $candNum !== null) {
            $diff = abs($targetNum - $candNum);
            $score += max(0, 100 - ($diff * 10));
        }
        if ($targetNorm !== '' && strpos($candNorm, $targetNorm) !== false) {
            $score += 30;
        } else {
            $tokens = $targetNorm === '' ? [] : explode(' ', $targetNorm);
            foreach ($tokens as $tok) {
                if ($tok !== '' && strpos($candNorm, $tok) !== false) {
                    $score += 5;
                }
            }
        }

        if ($score > $bestScore) {
            $bestScore = $score;
            $bestId = (int)$row['productID'];
        }
    }

    mysqli_stmt_close($stmt);
    return $bestId;
}

$accessoryKeywords = [
    'case', 'cover', 'silicone', 'leather', 'charger', 'cable', 'adapter', 'dock', 'stand', 'magsafe',
    'screen', 'protector', 'keyboard', 'pencil', 'pen', 'strap', 'band', 'skin', 'holder'
];

if ($action === 'choose') {
    $selectedId = isset($_POST['selected_product_id']) ? trim((string)$_POST['selected_product_id']) : '';
    $candidates = isset($_SESSION['product_candidates']) && is_array($_SESSION['product_candidates'])
        ? $_SESSION['product_candidates']
        : [];

    if ($selectedId === '' || !isset($candidates[$selectedId])) {
        mysqli_close($conn);
        header('Location: account.php?import=err&reason=pick');
        exit();
    }

    $selected = $candidates[$selectedId];
    unset($_SESSION['product_candidates']);
} else {
    if ($productName === '') {
        mysqli_close($conn);
        header('Location: account.php?import=err&reason=missing');
        exit();
    }

    $inputNorm = normalize_text($productName);
    $inputType = detect_product_type($inputNorm);

    $queries = [$productName];
    if (stripos($productName, 'apple') === false) {
        $queries[] = 'Apple ' . $productName;
    }
    if ($inputType !== 'accessory' && stripos($productName, $inputType) === false) {
        $queries[] = 'Apple ' . $inputType;
        $queries[] = $inputType;
    }

    $searchResults = [];
    foreach ($queries as $query) {
        $result = wikidata_search($query, 50);
        if (is_array($result)) {
            $searchResults = array_merge($searchResults, $result);
        }
    }

    if (!$searchResults) {
        mysqli_close($conn);
        header('Location: account.php?import=err&reason=notfound');
        exit();
    }

    $candidatePool = [];
    foreach ($searchResults as $row) {
        if (empty($row['id']) || empty($row['label'])) {
            continue;
        }
        $candidatePool[$row['id']] = [
            'id' => (string)$row['id'],
            'title' => (string)$row['label'],
            'description' => isset($row['description']) ? (string)$row['description'] : '',
            'thumbnail' => '',
            'productUrl' => isset($row['concepturi']) ? (string)$row['concepturi'] : ''
        ];
    }

    if (!$candidatePool) {
        mysqli_close($conn);
        header('Location: account.php?import=err&reason=notfound');
        exit();
    }

    $ranked = [];
    foreach ($candidatePool as $product) {
        $title = isset($product['title']) ? (string)$product['title'] : '';
        $description = isset($product['description']) ? (string)$product['description'] : '';
        $titleNorm = normalize_text($title);
        $descNorm = normalize_text($description);

        $score = 0;
        if ($titleNorm === $inputNorm) {
            $score += 100;
        }
        if ($inputNorm !== '' && strpos($titleNorm, $inputNorm) !== false) {
            $score += 60;
        }

        $inputTokens = $inputNorm === '' ? [] : explode(' ', $inputNorm);
        $allTokensPresent = true;
        foreach ($inputTokens as $tok) {
            if ($tok !== '' && strpos($titleNorm, $tok) === false) {
                $allTokensPresent = false;
                break;
            }
        }
        if ($allTokensPresent && $inputTokens) {
            $score += 40;
        }

        if ($inputType !== 'accessory') {
            if (contains_any($titleNorm, $accessoryKeywords) || contains_any($descNorm, $accessoryKeywords)) {
                $score -= 80;
            }
        }

        if ($inputType === 'iphone') {
            $score += strpos($titleNorm, 'iphone') !== false ? 30 : -50;
        } elseif ($inputType === 'ipad') {
            $score += strpos($titleNorm, 'ipad') !== false ? 30 : -50;
        } elseif ($inputType === 'macbook') {
            $score += strpos($titleNorm, 'macbook') !== false ? 30 : -50;
        } elseif ($inputType === 'airpods') {
            $score += strpos($titleNorm, 'airpods') !== false ? 30 : -50;
        }

        $ranked[] = [
            'score' => $score,
            'product' => $product
        ];
    }

    usort($ranked, function ($a, $b) {
        return $b['score'] <=> $a['score'];
    });

    $filtered = [];
    foreach ($ranked as $item) {
        $product = $item['product'];
        $titleNorm = normalize_text((string)$product['title']);
        $descNorm = normalize_text((string)$product['description']);

        if ($inputType !== 'accessory') {
            if (contains_any($titleNorm, $accessoryKeywords) || contains_any($descNorm, $accessoryKeywords)) {
                continue;
            }
        }

        $filtered[] = $item;
    }

    if (!$filtered) {
        $filtered = $ranked;
    }

    $candidates = [];
    $max = 24;
    foreach ($filtered as $item) {
        if (count($candidates) >= $max) {
            break;
        }
        $product = $item['product'];
        $id = isset($product['id']) ? (string)$product['id'] : '';
        if ($id === '') {
            continue;
        }
        $candidates[$id] = $product;
    }

    if (!$candidates) {
        mysqli_close($conn);
        header('Location: account.php?import=err&reason=notfound');
        exit();
    }

    $_SESSION['product_candidates'] = $candidates;

    mysqli_close($conn);
    header('Location: account.php?import=pick');
    exit();
}

$model = isset($selected['title']) ? strip_apple_brand((string)$selected['title']) : $productName;
if ($model === '') {
    $model = $productName;
}

$description = 'Apple ' . $model;
$thumbnail = find_local_image_path($conn, $brandId ?? 0, $model);
if ($thumbnail === '') {
    $thumbnail = 'assets/images/placeholder.png';
}
$category = isset($selected['category']) ? (string)$selected['category'] : '';

function category_id_from_name($name, $category)
{
    $haystack = strtolower($name . ' ' . $category);
    if (strpos($haystack, 'iphone') !== false) {
        return 20;
    }
    if (strpos($haystack, 'ipad') !== false) {
        return 21;
    }
    if (strpos($haystack, 'macbook') !== false) {
        return 22;
    }
    if (strpos($haystack, 'airpods') !== false) {
        return 23;
    }
    return 24;
}

$categoryId = category_id_from_name($model, $category);

$brandId = null;
$brandName = 'Apple';
$brandStmt = mysqli_prepare($conn, 'SELECT brandID FROM brands WHERE name = ? LIMIT 1');
if ($brandStmt) {
    mysqli_stmt_bind_param($brandStmt, 's', $brandName);
    mysqli_stmt_execute($brandStmt);
    $brandResult = mysqli_stmt_get_result($brandStmt);
    if ($brandResult && ($row = mysqli_fetch_assoc($brandResult))) {
        $brandId = (int)$row['brandID'];
    }
    mysqli_stmt_close($brandStmt);
}

if ($brandId === null) {
    $insertBrand = mysqli_prepare($conn, 'INSERT INTO brands (name) VALUES (?)');
    if ($insertBrand) {
        mysqli_stmt_bind_param($insertBrand, 's', $brandName);
        $okBrand = mysqli_stmt_execute($insertBrand);
        if ($okBrand) {
            $brandId = (int)mysqli_insert_id($conn);
        }
        mysqli_stmt_close($insertBrand);
    }
}

if ($brandId === null) {
    mysqli_close($conn);
    header('Location: account.php?import=err&reason=brand');
    exit();
}

$existsProductId = null;
$existsStmt = mysqli_prepare($conn, 'SELECT productID FROM products WHERE model = ? AND brandID = ? LIMIT 1');
if ($existsStmt) {
    mysqli_stmt_bind_param($existsStmt, 'si', $model, $brandId);
    mysqli_stmt_execute($existsStmt);
    $existsResult = mysqli_stmt_get_result($existsStmt);
    if ($existsResult && ($row = mysqli_fetch_assoc($existsResult))) {
        $existsProductId = (int)$row['productID'];
    }
    mysqli_stmt_close($existsStmt);
}

$hasImagePath = false;
$hasEan = false;
$colRes = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'imagePath'");
if ($colRes && mysqli_num_rows($colRes) > 0) {
    $hasImagePath = true;
}
if ($colRes) {
    mysqli_free_result($colRes);
}

$colRes = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'ean'");
if ($colRes && mysqli_num_rows($colRes) > 0) {
    $hasEan = true;
}
if ($colRes) {
    mysqli_free_result($colRes);
}

$columns = ['categoryID', 'brandID', 'model', 'description'];
$types = 'iiss';
$values = [$categoryId, $brandId, $model, $description];

if ($hasEan) {
    $columns[] = 'ean';
    $types .= 's';
    $values[] = null;
}

if ($hasImagePath) {
    $columns[] = 'imagePath';
    $types .= 's';
    $values[] = $thumbnail;
}

$placeholders = implode(', ', array_fill(0, count($columns), '?'));
$columnList = implode(', ', $columns);
$sql = "INSERT INTO products ($columnList) VALUES ($placeholders)";

$stmt = mysqli_prepare($conn, $sql);
if (!$stmt) {
    mysqli_close($conn);
    header('Location: account.php?import=err&reason=stmt');
    exit();
}

$bindParams = array_merge([$types], $values);
$refs = [];
foreach ($bindParams as $i => $value) {
    $refs[$i] = &$bindParams[$i];
}
call_user_func_array('mysqli_stmt_bind_param', array_merge([$stmt], $refs));

$ok = mysqli_stmt_execute($stmt);
$productId = $ok ? (int)mysqli_insert_id($conn) : 0;
mysqli_stmt_close($stmt);

if (!$ok && $existsProductId) {
    $productId = $existsProductId;
}

$attributesCopied = false;
if ($productId > 0 && !product_has_attributes($conn, $productId)) {
    $templateId = find_template_product_id($conn, $categoryId, $brandId, $model);
    if ($templateId) {
        $cloneStmt = mysqli_prepare(
            $conn,
            'INSERT IGNORE INTO productAttributes (productID, attributeID, valueString, valueNumber, valueBool) '
            . 'SELECT ?, attributeID, valueString, valueNumber, valueBool FROM productAttributes WHERE productID = ?'
        );
        if ($cloneStmt) {
            mysqli_stmt_bind_param($cloneStmt, 'ii', $productId, $templateId);
            $attributesCopied = mysqli_stmt_execute($cloneStmt);
            mysqli_stmt_close($cloneStmt);
        }
    }
}

$offersInserted = false;
$price = isset($selected['price']) ? (float)$selected['price'] : null;
$stock = isset($selected['stock']) ? (int)$selected['stock'] : null;
$productUrl = isset($selected['productUrl']) ? (string)$selected['productUrl'] : '';

$offersTable = mysqli_query($conn, "SHOW TABLES LIKE 'offers'");
$shopsTable = mysqli_query($conn, "SHOW TABLES LIKE 'shops'");
$hasOffers = $offersTable && mysqli_num_rows($offersTable) > 0;
$hasShops = $shopsTable && mysqli_num_rows($shopsTable) > 0;
if ($offersTable) {
    mysqli_free_result($offersTable);
}
if ($shopsTable) {
    mysqli_free_result($shopsTable);
}

if ($productId > 0 && $hasOffers && $hasShops && $price !== null) {
    $shopId = null;
    $shopName = 'DummyJSON';
    $shopUrl = 'https://dummyjson.com';

    $shopStmt = mysqli_prepare($conn, 'SELECT shopID FROM shops WHERE name = ? LIMIT 1');
    if ($shopStmt) {
        mysqli_stmt_bind_param($shopStmt, 's', $shopName);
        mysqli_stmt_execute($shopStmt);
        $shopResult = mysqli_stmt_get_result($shopStmt);
        if ($shopResult && ($row = mysqli_fetch_assoc($shopResult))) {
            $shopId = (int)$row['shopID'];
        }
        mysqli_stmt_close($shopStmt);
    }

    if ($shopId === null) {
        $insertShop = mysqli_prepare($conn, 'INSERT INTO shops (name, website) VALUES (?, ?)');
        if ($insertShop) {
            mysqli_stmt_bind_param($insertShop, 'ss', $shopName, $shopUrl);
            if (mysqli_stmt_execute($insertShop)) {
                $shopId = (int)mysqli_insert_id($conn);
            }
            mysqli_stmt_close($insertShop);
        }
    }

    if ($shopId !== null) {
        $shippingCost = 0.00;
        $inStock = ($stock !== null && $stock > 0) ? 1 : 0;
        $offerStmt = mysqli_prepare($conn, 'SELECT offerID FROM offers WHERE productID = ? AND shopID = ? LIMIT 1');
        if ($offerStmt) {
            mysqli_stmt_bind_param($offerStmt, 'ii', $productId, $shopId);
            mysqli_stmt_execute($offerStmt);
            $offerResult = mysqli_stmt_get_result($offerStmt);
            $offerRow = $offerResult ? mysqli_fetch_assoc($offerResult) : null;
            mysqli_stmt_close($offerStmt);

            if ($offerRow) {
                $offerId = (int)$offerRow['offerID'];
                $updOffer = mysqli_prepare(
                    $conn,
                    'UPDATE offers SET price = ?, shippingCost = ?, inStock = ?, productURL = ?, lastUpdated = NOW() WHERE offerID = ?'
                );
                if ($updOffer) {
                    mysqli_stmt_bind_param($updOffer, 'ddisi', $price, $shippingCost, $inStock, $productUrl, $offerId);
                    $offersInserted = mysqli_stmt_execute($updOffer);
                    mysqli_stmt_close($updOffer);
                }
            } else {
                $insOffer = mysqli_prepare(
                    $conn,
                    'INSERT INTO offers (productID, shopID, price, shippingCost, inStock, productURL, lastUpdated) VALUES (?, ?, ?, ?, ?, ?, NOW())'
                );
                if ($insOffer) {
                    mysqli_stmt_bind_param($insOffer, 'iiddis', $productId, $shopId, $price, $shippingCost, $inStock, $productUrl);
                    $offersInserted = mysqli_stmt_execute($insOffer);
                    mysqli_stmt_close($insOffer);
                }
            }
        }
    }
}

mysqli_close($conn);

if ($ok || $productId > 0) {
    unset($_SESSION['product_candidates']);
    header('Location: account.php?import=ok&imported=1&skipped=0');
    exit();
}

header('Location: account.php?import=err&reason=insert');
exit();
