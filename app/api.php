<?php
/**
 * Logbog PWA Backend API
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

$rawInput = file_get_contents('php://input');
$jsonData = [];
if (str_contains($contentType, 'application/json') && !empty($rawInput)) {
    $jsonData = json_decode($rawInput, true) ?: [];
}

// For POST-anmodninger ignoreres $_GET i data-payload for at forhindre parameter-forurening
if ($method === 'POST') {
    $input = array_merge($_POST, $jsonData);
} else {
    $input = $_GET;
}

$action = trim((string)($input['action'] ?? $_GET['action'] ?? ''));

function json_reply(array $data, int $code = 200): void {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Sikrer at skrivende/muterende handlinger kun kan kaldes via HTTP POST (modvirker CSRF via GET/links)
 */
function require_post_method(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_reply(['error' => 'Denne handling kræver en POST-anmodning'], 405);
    }
}

/**
 * Sikrer gyldigt CSRF-token på muterende handlinger
 */
function require_csrf_token(array $input): void {
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? null);
    if (!verify_csrf_token($provided)) {
        json_reply(['error' => 'Ugyldigt eller manglende sikkerhedstoken (CSRF). Genindlæs appen og prøv igen.'], 403);
    }
}

// -------------------------------------------------------------
// Handlinger der IKKE kræver autentificering
// -------------------------------------------------------------

// 1. Login med PIN-kode
if ($action === 'login') {
    require_post_method();
    $clientIp = get_client_ip();

    // Tjek om Lockdown er slået til (blokerer alle nye logins)
    if (is_lockdown_enabled()) {
        json_reply(['error' => '🔒 Logins er låst for nye enheder af administratoren (Lockdown aktiv).'], 403);
    }

    // Tjek for brute-force rate-limiting (både per IP og globalt)
    $rateLimit = is_ip_rate_limited($clientIp);
    if ($rateLimit['blocked']) {
        json_reply(['error' => 'For mange forkerte forsøg. Adgangen er midlertidigt blokeret i ' . $rateLimit['wait_minutes'] . ' minutter.'], 429);
    }

    $pin = trim((string)($input['pin'] ?? ''));
    if (empty($pin)) {
        json_reply(['error' => 'PIN-kode mangler'], 400);
    }

    if (verify_pin($pin)) {
        clear_failed_logins($clientIp);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $token = generate_auth_token();
        $_SESSION['logged_in'] = true;
        $csrfToken = get_csrf_token();
        set_auth_cookie($token, time() + (86400 * 365));

        json_reply([
            'success' => true,
            'csrf_token' => $csrfToken,
            'message' => 'Login godkendt'
        ]);
    } else {
        $attempts = record_failed_login($clientIp);
        $remaining = max(0, 5 - $attempts);
        $errMsg = 'Forkert PIN-kode';
        if ($remaining > 0) {
            $errMsg .= " ($remaining forsøg tilbage før midlertidig blokering)";
        } else {
            $errMsg .= " (Blokeret i 15 minutter)";
        }
        json_reply(['error' => $errMsg], 401);
    }
}

// 2. Tjek login-status
if ($action === 'check_auth') {
    $authed = is_authenticated();
    json_reply([
        'authenticated' => $authed,
        'csrf_token' => $authed ? get_csrf_token() : null
    ]);
}

// -------------------------------------------------------------
// Alle efterfølgende handlinger KRÆVER autentificering
// -------------------------------------------------------------
require_auth(true);

// 3. Opret nyt indlæg
if ($action === 'create_post') {
    require_post_method();
    require_csrf_token($input);

    $title = trim((string)($input['title'] ?? ''));
    $content = trim((string)($input['content'] ?? ''));
    $location = trim((string)($input['location'] ?? ''));
    $latitude = isset($input['latitude']) && is_numeric($input['latitude']) ? (float)$input['latitude'] : null;
    $longitude = isset($input['longitude']) && is_numeric($input['longitude']) ? (float)$input['longitude'] : null;
    $publishedAt = normalize_datetime_input($input['published_at'] ?? '');
    $status = (($input['status'] ?? 'published') === 'draft') ? 'draft' : 'published';

    if (empty($title)) {
        $title = 'Log ' . date('d.m.Y', strtotime($publishedAt));
    }

    // Håndskrift (valgfrit – kan bruges under et foto eller helt uden foto)
    $handwritingImageData = trim((string)($input['handwriting_image_data'] ?? ''));
    $handwritingDataRaw = $input['handwriting_data'] ?? null;
    $handwritingDataJson = null;
    if (is_array($handwritingDataRaw)) {
        $handwritingDataJson = json_encode($handwritingDataRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } elseif (is_string($handwritingDataRaw) && trim($handwritingDataRaw) !== '') {
        $decodedHw = json_decode($handwritingDataRaw, true);
        if (is_array($decodedHw)) {
            $handwritingDataJson = json_encode($decodedHw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
    if ($handwritingDataJson !== null && strlen($handwritingDataJson) > 3 * 1024 * 1024) {
        json_reply(['error' => 'Håndskriftsdata er for store (maks 3 MB)'], 400);
    }

    // Billede(r) kan komme som images_data (array op til 3), image_data (base64) eller $_FILES
    $rawImages = [];
    if (!empty($input['images_data']) && is_array($input['images_data'])) {
        $rawImages = array_slice($input['images_data'], 0, 3);
    } elseif (!empty($input['image_data'])) {
        $rawImages = [$input['image_data']];
    } elseif (!empty($_FILES['image'])) {
        $rawImages = [$_FILES['image']];
    }

    if (empty($rawImages) && $handwritingImageData === '') {
        json_reply(['error' => 'Du skal enten uploade mindst ét billede eller lave en håndskreven indførsel'], 400);
    }

    $savedPaths = [];
    $handwritingImagePath = null;
    try {
        foreach ($rawImages as $imgItem) {
            if (!empty($imgItem)) {
                $p = save_image_data($imgItem);
                ensure_thumbnail($p);
                $savedPaths[] = $p;
            }
        }
        if ($handwritingImageData !== '') {
            $handwritingImagePath = save_image_data($handwritingImageData);
        }
    } catch (Exception $e) {
        foreach ($savedPaths as $sp) {
            delete_uploaded_image($sp);
        }
        if ($handwritingImagePath) {
            delete_uploaded_image($handwritingImagePath);
        }
        json_reply(['error' => $e->getMessage()], 400);
    }

    if (empty($savedPaths) && empty($handwritingImagePath)) {
        json_reply(['error' => 'Du skal enten uploade mindst ét gyldigt billede eller gemme håndskrift'], 400);
    }
    $imagePath = $savedPaths[0] ?? '';

    // Håndter EXIF-data (kan sendes fra app'en eller udtrækkes fra primær billedfil)
    $exifCamera = trim((string)($input['exif_camera'] ?? ''));
    $exifLens = trim((string)($input['exif_lens'] ?? ''));
    $exifFocal = trim((string)($input['exif_focal'] ?? ''));
    $exifAperture = trim((string)($input['exif_aperture'] ?? ''));
    $exifShutter = trim((string)($input['exif_shutter'] ?? ''));
    $exifIso = trim((string)($input['exif_iso'] ?? ''));

    if ($imagePath !== '' && empty($exifCamera) && empty($exifLens) && empty($exifFocal) && empty($exifAperture) && empty($exifShutter) && empty($exifIso)) {
        $extractedExif = extract_exif_from_image_file(UPLOADS_DIR . '/' . $imagePath);
        $exifCamera = $extractedExif['camera'] ?? null;
        $exifLens = $extractedExif['lens'] ?? null;
        $exifFocal = $extractedExif['focal'] ?? null;
        $exifAperture = $extractedExif['aperture'] ?? null;
        $exifShutter = $extractedExif['shutter'] ?? null;
        $exifIso = $extractedExif['iso'] ?? null;
    }

    $slug = slugify($title);
    $db = get_db();

    // Stil til Open Graph delingskort (notebook er standard)
    $validStyles = ['polaroid', 'darkroom', 'notebook', 'raw'];
    $ogStyle = trim((string)($input['og_style'] ?? 'notebook'));
    if (!in_array($ogStyle, $validStyles, true)) {
        $ogStyle = 'notebook';
    }

    // Generer et unikt, ikke-fortløbende UID til permalinks
    $uid = generate_post_uid();
    $stmtCheck = $db->prepare("SELECT COUNT(*) FROM posts WHERE uid = :uid");
    $stmtCheck->execute([':uid' => $uid]);
    while ($stmtCheck->fetchColumn() > 0) {
        $uid = generate_post_uid();
        $stmtCheck->execute([':uid' => $uid]);
    }

    $stmt = $db->prepare("
        INSERT INTO posts (
            uid, title, slug, content, image_path, handwriting_image, handwriting_data,
            location, latitude, longitude, published_at, status,
            og_style, exif_camera, exif_lens, exif_focal, exif_aperture, exif_shutter, exif_iso, created_at, updated_at
        )
        VALUES (
            :uid, :title, :slug, :content, :image_path, :handwriting_image, :handwriting_data,
            :location, :latitude, :longitude, :published_at, :status,
            :og_style, :exif_camera, :exif_lens, :exif_focal, :exif_aperture, :exif_shutter, :exif_iso, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
        )
    ");

    $success = $stmt->execute([
        ':uid' => $uid,
        ':title' => $title,
        ':slug' => $slug,
        ':content' => $content,
        ':image_path' => $imagePath,
        ':handwriting_image' => $handwritingImagePath,
        ':handwriting_data' => $handwritingImagePath ? $handwritingDataJson : null,
        ':location' => $location,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':published_at' => $publishedAt,
        ':status' => $status,
        ':og_style' => $ogStyle,
        ':exif_camera' => $exifCamera ?: null,
        ':exif_lens' => $exifLens ?: null,
        ':exif_focal' => $exifFocal ?: null,
        ':exif_aperture' => $exifAperture ?: null,
        ':exif_shutter' => $exifShutter ?: null,
        ':exif_iso' => $exifIso ?: null
    ]);

    if ($success) {
        $newId = (int)$db->lastInsertId();
        set_post_images($newId, $savedPaths);

        // Gem tags hvis angivet (array eller kommasepareret streng)
        $tagsInput = $input['tags'] ?? [];
        if (is_string($tagsInput)) {
            $tagsInput = explode(',', $tagsInput);
        }
        if (is_array($tagsInput)) {
            set_post_tags($newId, $tagsInput);
        }

        json_reply([
            'success' => true,
            'id' => $newId,
            'uid' => $uid,
            'status' => $status,
            'message' => $status === 'draft' ? 'Kladde gemt!' : 'Indlæg oprettet!',
            'post_url' => get_post_url($uid)
        ]);
    } else {
        json_reply(['error' => 'Kunne ikke gemme indlægget i databasen'], 500);
    }
}

// 4. Hent liste af indlæg (til admin-oversigt med søgning, paginering og manglende datoer)
if ($action === 'get_posts') {
    $q = trim((string)($input['q'] ?? ''));
    $limit = max(1, min(100, (int)($input['limit'] ?? 50)));
    $offset = max(0, (int)($input['offset'] ?? 0));

    $posts = search_admin_posts($q, $limit, $offset);
    $total = count_admin_posts($q);

    foreach ($posts as &$p) {
        $p['tags'] = get_post_tags((int)$p['id']);
        $p['images'] = get_post_images((int)$p['id'], $p['image_path'] ?? null);
        $p['exif_formatted'] = format_exif($p);
        $p['has_handwriting'] = !empty($p['handwriting_image']);
        unset($p['handwriting_data']);
    }
    unset($p);

    // Find manglende dage blandt de seneste 14 dage (kun til hjælp inde i fotografens private app)
    $db = get_db();
    $sinceDate = date('Y-m-d', strtotime('-13 days'));
    $stmtDates = $db->prepare("SELECT DISTINCT substr(published_at, 1, 10) FROM posts WHERE published_at >= :since");
    $stmtDates->execute([':since' => $sinceDate]);
    $postedDates = array_flip($stmtDates->fetchAll(PDO::FETCH_COLUMN));

    $missingDates = [];
    for ($i = 0; $i < 14; $i++) {
        $ts = strtotime("-$i days");
        $dIso = date('Y-m-d', $ts);
        if (!isset($postedDates[$dIso])) {
            $missingDates[] = [
                'date_iso' => $dIso,
                'label' => ($i === 0) ? 'I dag (' . date('d.m', $ts) . ')' : (($i === 1) ? 'I går (' . date('d.m', $ts) . ')' : date('d.m.Y', $ts))
            ];
        }
    }

    json_reply([
        'posts' => $posts,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'missing_recent_dates' => $missingDates
    ]);
}

// 5. Hent et enkelt indlæg
if ($action === 'get_post') {
    $id = (int)($input['id'] ?? 0);
    $post = get_post_by_id($id);
    if ($post) {
        $post['tags'] = get_post_tags($id);
        $post['images'] = get_post_images($id, $post['image_path'] ?? null);
        $post['exif_formatted'] = format_exif($post);
        json_reply(['post' => $post]);
    } else {
        json_reply(['error' => 'Indlægget findes ikke'], 404);
    }
}

// Hent alle brugte tags (til hurtig-chips i skrivefladen)
if ($action === 'get_tags') {
    $tags = get_all_tags_with_counts();
    json_reply(['tags' => $tags]);
}

// 6. Opdater et eksisterende indlæg
if ($action === 'update_post') {
    require_post_method();
    require_csrf_token($input);

    $id = (int)($input['id'] ?? 0);
    $post = get_post_by_id($id);
    if (!$post) {
        json_reply(['error' => 'Indlægget findes ikke'], 404);
    }

    $title = trim((string)($input['title'] ?? $post['title']));
    $content = trim((string)($input['content'] ?? $post['content']));
    $location = trim((string)($input['location'] ?? $post['location']));
    $publishedAt = normalize_datetime_input($input['published_at'] ?? $post['published_at']);
    $latitude = isset($input['latitude']) && is_numeric($input['latitude']) ? (float)$input['latitude'] : $post['latitude'];
    $longitude = isset($input['longitude']) && is_numeric($input['longitude']) ? (float)$input['longitude'] : $post['longitude'];
    $status = isset($input['status']) ? (($input['status'] === 'draft') ? 'draft' : 'published') : ($post['status'] ?? 'published');

    $currentImages = get_post_images($id, $post['image_path'] ?? null);
    $finalImages = $currentImages;

    if (isset($input['existing_images']) && is_array($input['existing_images'])) {
        $kept = [];
        foreach ($input['existing_images'] as $ex) {
            $b = basename((string)$ex);
            if (in_array($b, $currentImages, true) && !in_array($b, $kept, true)) {
                $kept[] = $b;
            }
        }
        $finalImages = $kept;
    }

    if (!empty($input['images_data']) && is_array($input['images_data'])) {
        foreach ($input['images_data'] as $imgData) {
            if (count($finalImages) >= 3) break;
            if (!empty($imgData)) {
                try {
                    $newPath = save_image_data($imgData);
                    ensure_thumbnail($newPath);
                    $finalImages[] = $newPath;
                } catch (Exception $e) {
                    json_reply(['error' => 'Kunne ikke gemme nyt billede: ' . $e->getMessage()], 400);
                }
            }
        }
    } elseif (!empty($input['image_data'])) {
        try {
            $newImagePath = save_image_data($input['image_data']);
            ensure_thumbnail($newImagePath);
            $finalImages = [$newImagePath];
        } catch (Exception $e) {
            json_reply(['error' => 'Kunne ikke gemme nyt billede: ' . $e->getMessage()], 400);
        }
    }

    if (!empty($input['remove_images'])) {
        $finalImages = [];
    }

    // Håndter opdatering eller fjernelse af håndskrift
    $currentHwImage = $post['handwriting_image'] ?? null;
    $finalHwImage = $currentHwImage;
    $finalHwData = $post['handwriting_data'] ?? null;
    $newHwImageSaved = null;

    if (!empty($input['clear_handwriting'])) {
        $finalHwImage = null;
        $finalHwData = null;
    } elseif (!empty($input['handwriting_image_data'])) {
        $hwImgData = trim((string)$input['handwriting_image_data']);
        $hwDataRaw = $input['handwriting_data'] ?? null;
        $hwDataJson = null;
        if (is_array($hwDataRaw)) {
            $hwDataJson = json_encode($hwDataRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif (is_string($hwDataRaw) && trim($hwDataRaw) !== '') {
            $decodedHw = json_decode($hwDataRaw, true);
            if (is_array($decodedHw)) {
                $hwDataJson = json_encode($decodedHw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        if ($hwDataJson !== null && strlen($hwDataJson) > 3 * 1024 * 1024) {
            json_reply(['error' => 'Håndskriftsdata er for store (maks 3 MB)'], 400);
        }
        try {
            $newHwImageSaved = save_image_data($hwImgData);
            $finalHwImage = $newHwImageSaved;
            $finalHwData = $hwDataJson;
        } catch (Exception $e) {
            json_reply(['error' => 'Kunne ikke gemme håndskrift: ' . $e->getMessage()], 400);
        }
    }

    if (empty($finalImages) && empty($finalHwImage)) {
        if ($newHwImageSaved) {
            delete_uploaded_image($newHwImageSaved);
        }
        json_reply(['error' => 'Et indlæg skal have mindst ét billede eller en håndskreven note'], 400);
    }

    // Slet billedfiler der blev fjernet
    foreach ($currentImages as $oldImg) {
        if (!in_array($oldImg, $finalImages, true)) {
            delete_uploaded_image($oldImg);
        }
    }
    if (!empty($currentHwImage) && $currentHwImage !== $finalHwImage) {
        delete_uploaded_image($currentHwImage);
    }
    $imagePath = $finalImages[0] ?? '';

    $validStyles = ['polaroid', 'darkroom', 'notebook', 'raw'];
    $ogStyle = isset($input['og_style']) ? trim((string)$input['og_style']) : ($post['og_style'] ?? 'notebook');
    if (!in_array($ogStyle, $validStyles, true)) {
        $ogStyle = $post['og_style'] ?? 'notebook';
    }

    $db = get_db();
    $stmt = $db->prepare("
        UPDATE posts 
        SET title = :title, 
            content = :content, 
            location = :location, 
            latitude = :latitude, 
            longitude = :longitude, 
            published_at = :published_at, 
            status = :status,
            image_path = :image_path,
            handwriting_image = :handwriting_image,
            handwriting_data = :handwriting_data,
            og_style = :og_style,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
    ");

    $stmt->execute([
        ':title' => $title,
        ':content' => $content,
        ':location' => $location,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':published_at' => $publishedAt,
        ':status' => $status,
        ':image_path' => $imagePath,
        ':handwriting_image' => $finalHwImage,
        ':handwriting_data' => $finalHwData,
        ':og_style' => $ogStyle,
        ':id' => $id
    ]);

    set_post_images($id, $finalImages);

    // Ryd eventuelt cached Open Graph billede, så det opdateres med de nye data
    delete_og_image_cache($post['uid'] ?? (string)$id);

    // Opdater tags hvis sendt med
    if (isset($input['tags'])) {
        $tagsInput = $input['tags'];
        if (is_string($tagsInput)) {
            $tagsInput = explode(',', $tagsInput);
        }
        if (is_array($tagsInput)) {
            set_post_tags($id, $tagsInput);
        }
    }

    // Opdater EXIF hvis sendt med
    if (
        isset($input['exif_camera']) ||
        isset($input['exif_lens']) ||
        isset($input['exif_focal']) ||
        isset($input['exif_aperture']) ||
        isset($input['exif_shutter']) ||
        isset($input['exif_iso'])
    ) {
        $exifCamera = trim((string)($input['exif_camera'] ?? ($post['exif_camera'] ?? '')));
        $exifLens = trim((string)($input['exif_lens'] ?? ($post['exif_lens'] ?? '')));
        $exifFocal = trim((string)($input['exif_focal'] ?? ($post['exif_focal'] ?? '')));
        $exifAperture = trim((string)($input['exif_aperture'] ?? ($post['exif_aperture'] ?? '')));
        $exifShutter = trim((string)($input['exif_shutter'] ?? ($post['exif_shutter'] ?? '')));
        $exifIso = trim((string)($input['exif_iso'] ?? ($post['exif_iso'] ?? '')));
        $stmtExif = $db->prepare("
            UPDATE posts 
            SET exif_camera = :cam, exif_lens = :lens, exif_focal = :foc, exif_aperture = :ap, exif_shutter = :sh, exif_iso = :iso 
            WHERE id = :id
        ");
        $stmtExif->execute([
            ':cam' => $exifCamera ?: null,
            ':lens' => $exifLens ?: null,
            ':foc' => $exifFocal ?: null,
            ':ap' => $exifAperture ?: null,
            ':sh' => $exifShutter ?: null,
            ':iso' => $exifIso ?: null,
            ':id' => $id
        ]);
    }

    json_reply(['success' => true, 'message' => 'Indlægget er opdateret']);
}

// 7. Slet et indlæg
if ($action === 'delete_post') {
    require_post_method();
    require_csrf_token($input);

    $id = (int)($input['id'] ?? 0);
    $post = get_post_by_id($id);
    if (!$post) {
        json_reply(['error' => 'Indlægget findes ikke'], 404);
    }

    // Slet alle billedfiler tilhørende indlægget sikkert
    $allImgs = get_post_images($id, $post['image_path'] ?? null);
    foreach ($allImgs as $imgP) {
        delete_uploaded_image($imgP);
    }
    if (!empty($post['handwriting_image'])) {
        delete_uploaded_image($post['handwriting_image']);
    }
    delete_og_image_cache($post['uid'] ?? (string)$id);

    $db = get_db();
    $stmtPt = $db->prepare("DELETE FROM post_tags WHERE post_id = :id");
    $stmtPt->execute([':id' => $id]);

    $stmt = $db->prepare("DELETE FROM posts WHERE id = :id");
    $stmt->execute([':id' => $id]);

    // Ryd op i eventuelle tags der ikke længere optræder på andre indlæg
    cleanup_unused_tags();

    json_reply(['success' => true, 'message' => 'Indlægget er slettet']);
}

// 8. Opdater PIN-kode (kræver nuværende PIN og mindst 6 tegn)
if ($action === 'update_pin') {
    require_post_method();
    require_csrf_token($input);

    $currentPin = trim((string)($input['current_pin'] ?? ''));
    $newPin = trim((string)($input['new_pin'] ?? ''));
    if (empty($currentPin) || !verify_pin($currentPin)) {
        json_reply(['error' => 'Nuværende PIN-kode er forkert'], 403);
    }
    if (strlen($newPin) < 6) {
        json_reply(['error' => 'Ny PIN-kode skal være på mindst 6 tegn'], 400);
    }

    try {
        if (update_pin($newPin)) {
            revoke_all_tokens();
            $freshToken = generate_auth_token();
            set_auth_cookie($freshToken, time() + (86400 * 365));
            json_reply([
                'success' => true,
                'csrf_token' => get_csrf_token(),
                'message' => 'PIN-koden er ændret, og gamle sessioner er nulstillet'
            ]);
        } else {
            json_reply(['error' => 'Kunne ikke opdatere PIN-kode'], 500);
        }
    } catch (Throwable $e) {
        error_log('PIN update fejl: ' . $e->getMessage());
        json_reply(['error' => 'Der opstod en fejl under opdatering af PIN-kode'], 500);
    }
}

// 9. Download backup af SQLite database
if ($action === 'backup') {
    require_post_method();
    require_csrf_token($input);

    if (!file_exists(DB_PATH)) {
        json_reply(['error' => 'Databasen er ikke fundet'], 404);
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="logbog_backup_' . date('Y-m-d_His') . '.db"');
    header('Content-Length: ' . filesize(DB_PATH));
    readfile(DB_PATH);
    exit;
}

// 10. Hent indstillinger (sikkerhed + logbog-konfiguration + tekster)
if ($action === 'get_settings') {
    $baseDefaults = logbog_base_default_texts();
    $effectiveTexts = [];
    foreach ($baseDefaults as $tKey => $tDefault) {
        $effectiveTexts[$tKey] = t($tKey);
    }

    json_reply([
        'lockdown' => is_lockdown_enabled(),
        'app_version' => defined('APP_VERSION') ? (string)APP_VERSION : '1.0.0',
        'app_github_repo' => defined('APP_GITHUB_REPO') ? (string)APP_GITHUB_REPO : 'AdamBindslev/fotologbog',
        'has_local_config_file' => defined('LOGBOG_HAS_LOCAL_CONFIG_FILE') && LOGBOG_HAS_LOCAL_CONFIG_FILE,
        'db_config_saved' => defined('LOGBOG_DB_CONFIG_SAVED') && LOGBOG_DB_CONFIG_SAVED,
        'site_config' => [
            'site_title' => defined('SITE_TITLE') ? (string)SITE_TITLE : 'FOTOLOGBOG // SYS.LOG',
            'site_subtitle' => defined('SITE_SUBTITLE') ? (string)SITE_SUBTITLE : '',
            'site_author' => defined('SITE_AUTHOR') ? (string)SITE_AUTHOR : 'Fotograf',
            'site_description' => defined('SITE_DESCRIPTION') ? (string)SITE_DESCRIPTION : '',
            'posts_per_page' => defined('POSTS_PER_PAGE') ? (int)POSTS_PER_PAGE : 10,
            'counter_dev_id' => defined('COUNTER_DEV_ID') ? (string)COUNTER_DEV_ID : '',
            'colophon_repo_url' => defined('COLOPHON_REPO_URL') ? (string)COLOPHON_REPO_URL : '',
            'site_url' => defined('SITE_URL') ? (string)SITE_URL : '',
            'trust_proxy_headers' => defined('TRUST_PROXY_HEADERS') && TRUST_PROXY_HEADERS === true,
        ],
        'site_texts' => $effectiveTexts,
        'default_texts' => $baseDefaults,
    ]);
}

// 10b. Gem logbog-konfiguration i SQLite (erstatter behovet for config.local.php)
if ($action === 'save_site_config') {
    require_post_method();
    require_csrf_token($input);

    $siteTitle = trim((string)($input['site_title'] ?? ''));
    $siteSubtitle = trim((string)($input['site_subtitle'] ?? ''));
    $siteAuthor = trim((string)($input['site_author'] ?? ''));
    $siteDescription = trim((string)($input['site_description'] ?? ''));
    $postsPerPage = (int)($input['posts_per_page'] ?? 10);
    $counterDevId = trim((string)($input['counter_dev_id'] ?? ''));
    $colophonRepoUrl = trim((string)($input['colophon_repo_url'] ?? ''));
    $siteUrl = trim((string)($input['site_url'] ?? ''));
    $trustProxyHeaders = !empty($input['trust_proxy_headers']) && $input['trust_proxy_headers'] !== '0' && $input['trust_proxy_headers'] !== 'false';

    if ($siteTitle === '') {
        json_reply(['error' => 'Sidetitel må ikke være tom'], 400);
    }
    if ($siteAuthor === '') {
        json_reply(['error' => 'Forfatter / fotograf må ikke være tom'], 400);
    }
    if (mb_strlen($siteTitle) > 160 || mb_strlen($siteSubtitle) > 200 || mb_strlen($siteAuthor) > 120 || mb_strlen($siteDescription) > 500) {
        json_reply(['error' => 'Et eller flere felter er for lange'], 400);
    }
    if ($postsPerPage < 1 || $postsPerPage > 100) {
        json_reply(['error' => 'Antal indlæg pr. side skal være mellem 1 og 100'], 400);
    }
    if (mb_strlen($counterDevId) > 120) {
        json_reply(['error' => 'Counter.dev ID er for langt'], 400);
    }
    if ($colophonRepoUrl !== '' && !preg_match('#^https?://#i', $colophonRepoUrl)) {
        json_reply(['error' => 'Kolofon-link skal starte med http:// eller https:// (eller stå tomt)'], 400);
    }
    if ($siteUrl !== '' && !preg_match('#^https?://#i', $siteUrl)) {
        json_reply(['error' => 'Fast domæne-URL skal starte med http:// eller https:// (eller stå tomt)'], 400);
    }
    if (mb_strlen($colophonRepoUrl) > 300 || mb_strlen($siteUrl) > 300) {
        json_reply(['error' => 'URL er for lang'], 400);
    }

    $db = get_db();
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (:k, :v)");
        $pairs = [
            'cfg_saved' => '1',
            'cfg_site_title' => $siteTitle,
            'cfg_site_subtitle' => $siteSubtitle,
            'cfg_site_author' => $siteAuthor,
            'cfg_site_description' => $siteDescription,
            'cfg_posts_per_page' => (string)$postsPerPage,
            'cfg_counter_dev_id' => $counterDevId,
            'cfg_colophon_repo_url' => $colophonRepoUrl,
            'cfg_site_url' => rtrim($siteUrl, '/'),
            'cfg_trust_proxy_headers' => $trustProxyHeaders ? '1' : '0',
        ];
        foreach ($pairs as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v]);
        }

        // Hvis brugeren migrerer fra config.local.php første gang, så bevar evt. tekst-overskrivninger fra filen
        $hasDbTexts = $db->query("SELECT 1 FROM settings WHERE key = 'site_texts_json'")->fetchColumn();
        if (!$hasDbTexts) {
            $baseDefaults = logbog_base_default_texts();
            $migratedTexts = [];
            foreach ($baseDefaults as $tKey => $tDefault) {
                $curVal = t($tKey);
                if ($curVal !== $tDefault) {
                    $migratedTexts[$tKey] = $curVal;
                }
            }
            if (!empty($migratedTexts)) {
                $stmt->execute([
                    ':k' => 'site_texts_json',
                    ':v' => json_encode($migratedTexts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                ]);
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        json_reply(['error' => 'Kunne ikke gemme indstillinger i databasen'], 500);
    }

    $hasLocal = defined('LOGBOG_HAS_LOCAL_CONFIG_FILE') && LOGBOG_HAS_LOCAL_CONFIG_FILE;
    json_reply([
        'success' => true,
        'db_config_saved' => true,
        'has_local_config_file' => $hasLocal,
        'message' => $hasLocal
            ? '✓ Indstillinger gemt i databasen. Du kan nu trygt slette config.local.php.'
            : '✓ Logbog-indstillinger er gemt!'
    ]);
}

// 10c. Gem brugerdefinerede tekster ($SITE_TEXTS) i SQLite
if ($action === 'save_site_texts') {
    require_post_method();
    require_csrf_token($input);

    $baseDefaults = logbog_base_default_texts();
    $resetAll = !empty($input['reset']);
    $incoming = is_array($input['texts'] ?? null) ? $input['texts'] : [];
    $overrides = [];

    if (!$resetAll) {
        foreach ($baseDefaults as $tKey => $tDefault) {
            if (array_key_exists($tKey, $incoming)) {
                $val = trim((string)$incoming[$tKey]);
                if (mb_strlen($val) > 500) {
                    json_reply(['error' => 'Teksten for "' . $tKey . '" er for lang (maks 500 tegn)'], 400);
                }
                if ($val !== '' && $val !== $tDefault) {
                    $overrides[$tKey] = $val;
                }
            }
        }
    }

    $db = get_db();
    if (empty($overrides)) {
        $stmtDel = $db->prepare("DELETE FROM settings WHERE key = 'site_texts_json'");
        $stmtDel->execute();
    } else {
        $stmtUp = $db->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('site_texts_json', :v)");
        $stmtUp->execute([':v' => json_encode($overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    $effectiveTexts = [];
    foreach ($baseDefaults as $tKey => $tDefault) {
        $effectiveTexts[$tKey] = $overrides[$tKey] ?? $tDefault;
    }

    json_reply([
        'success' => true,
        'site_texts' => $effectiveTexts,
        'message' => $resetAll ? '✓ Alle tekster er nulstillet til standard.' : '✓ Tekster er gemt!'
    ]);
}

// 11. Slå Lockdown til/fra
if ($action === 'toggle_lockdown') {
    require_post_method();
    require_csrf_token($input);

    $current = is_lockdown_enabled();
    $newStatus = !$current;
    set_lockdown($newStatus);
    json_reply([
        'success' => true,
        'lockdown' => $newStatus,
        'message' => $newStatus ? '🔒 Lockdown aktiveret: Alle nye logins er nu blokeret!' : '🔓 Lockdown deaktiveret: Nye logins er tilladt.'
    ]);
}

// 12. Log alle andre enheder ud (roter token-nøgle, men behold aktuel enhed)
if ($action === 'revoke_sessions') {
    require_post_method();
    require_csrf_token($input);
    revoke_all_tokens();
    $freshToken = generate_auth_token();
    set_auth_cookie($freshToken, time() + (86400 * 365));
    json_reply([
        'success' => true,
        'csrf_token' => get_csrf_token(),
        'message' => 'Alle andre enheder og tidligere tokens er nu logget ud.'
    ]);
}

// 13. Log ud
if ($action === 'logout') {
    require_post_method();
    require_csrf_token($input);

    $_SESSION = [];
    if (session_id()) {
        session_destroy();
    }
    set_auth_cookie('', time() - 3600);
    json_reply(['success' => true, 'message' => 'Logget ud']);
}

// 14. Hent private postkort / stille nik til fotografens indbakke
if ($action === 'get_postcards') {
    $db = get_db();
    $stmt = $db->query("
        SELECT pc.id, pc.post_id, pc.kind, pc.sender_name, pc.sender_contact, pc.message, pc.is_read, pc.created_at,
               p.title AS post_title, p.uid AS post_uid, p.image_path AS post_image_path, p.handwriting_image AS post_handwriting_image, p.published_at AS post_published_at
        FROM postcards pc
        INNER JOIN posts p ON p.id = pc.post_id
        ORDER BY pc.created_at DESC, pc.id DESC
        LIMIT 100
    ");
    $rows = $stmt ? $stmt->fetchAll() : [];

    $unreadStmt = $db->query("SELECT COUNT(*) FROM postcards WHERE is_read = 0");
    $unreadCount = (int)$unreadStmt->fetchColumn();

    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['post_id'] = (int)$r['post_id'];
        $r['is_read'] = (int)$r['is_read'];
        $r['post_thumb_url'] = !empty($r['post_image_path'])
            ? get_thumbnail_url($r['post_image_path'])
            : (!empty($r['post_handwriting_image']) ? (UPLOADS_URL . '/' . rawurlencode(basename($r['post_handwriting_image']))) : '');
        $r['post_url'] = get_post_url([
            'id' => $r['post_id'],
            'uid' => $r['post_uid'],
            'title' => $r['post_title'],
            'published_at' => $r['post_published_at']
        ]);
    }
    unset($r);

    json_reply([
        'success' => true,
        'unread_count' => $unreadCount,
        'postcards' => $rows
    ]);
}

// 15. Marker postkort som læst (enkeltvis eller alle)
if ($action === 'mark_postcard_read') {
    require_post_method();
    require_csrf_token($input);

    $db = get_db();
    if (!empty($input['all'])) {
        $db->exec("UPDATE postcards SET is_read = 1 WHERE is_read = 0");
    } else {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            json_reply(['error' => 'Ugyldigt postkort-ID'], 400);
        }
        $stmt = $db->prepare("UPDATE postcards SET is_read = 1 WHERE id = :id");
        $stmt->execute([':id' => $id]);
    }

    $unreadCount = (int)$db->query("SELECT COUNT(*) FROM postcards WHERE is_read = 0")->fetchColumn();
    json_reply(['success' => true, 'unread_count' => $unreadCount]);
}

// 16. Slet et postkort
if ($action === 'delete_postcard') {
    require_post_method();
    require_csrf_token($input);

    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        json_reply(['error' => 'Ugyldigt postkort-ID'], 400);
    }
    $db = get_db();
    $stmt = $db->prepare("DELETE FROM postcards WHERE id = :id");
    $stmt->execute([':id' => $id]);

    $unreadCount = (int)$db->query("SELECT COUNT(*) FROM postcards WHERE is_read = 0")->fetchColumn();
    json_reply(['success' => true, 'unread_count' => $unreadCount]);
}

json_reply(['error' => 'Ukendt handling: ' . htmlspecialchars($action)], 400);
