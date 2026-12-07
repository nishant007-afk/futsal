<?php
// POST handlers for manager/grounds.php  -  keeps the main page view-focused.
// Paths use __DIR__ relative to manager/ (this file lives beside grounds.php).
if (!defined('GOALSPACE_BOOTED')) {
    http_response_code(403);
    exit('Forbidden');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_ground'])) {
    verify_csrf();
    $id = (int)$_POST['delete_ground'];
    if (user_owns_ground($id)) {
        // Bookings now use ON DELETE RESTRICT, but check first so the manager
        // gets a useful message instead of a foreign-key error. Active future
        // games must be cancelled explicitly; historical courts are archived.
        $future = $conn->prepare('SELECT COUNT(*) AS c FROM bookings WHERE ground_id = ? AND status = "confirmed" AND (booking_date > CURDATE() OR (booking_date = CURDATE() AND start_time >= CURTIME()))');
        $future->bind_param('i', $id);
        $future->execute();
        $futureCount = (int)($future->get_result()->fetch_assoc()['c'] ?? 0);
        $future->close();
        $total = $conn->prepare('SELECT COUNT(*) AS c FROM bookings WHERE ground_id = ?');
        $total->bind_param('i', $id);
        $total->execute();
        $bookingCount = (int)($total->get_result()->fetch_assoc()['c'] ?? 0);
        $total->close();

        if ($futureCount > 0) {
            set_flash_error(
                'This court still has upcoming bookings.',
                'Deleting it would erase ' . $futureCount . ' confirmed reservation(s) and their payment history.',
                'Cancel or move those bookings first, or set the court to Inactive.',
                'manager/grounds'
            );
        } elseif ($bookingCount > 0) {
            $stmt = $conn->prepare('UPDATE grounds SET is_active = 0 WHERE id = ? AND manager_id = ?');
            $stmt->bind_param('ii', $id, $_SESSION['user_id']);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                set_flash('success', 'Court archived and hidden. Its booking and payment history is preserved.');
            } else {
                set_flash('error', 'Could not archive court.');
            }
        } else {
            $stmt = $conn->prepare('DELETE FROM grounds WHERE id = ? AND manager_id = ?');
            $stmt->bind_param('ii', $id, $_SESSION['user_id']);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                set_flash('success', 'Court deleted. It had no bookings.');
            } else {
                set_flash('error', 'Could not delete court.');
            }
        }
    } else {
        set_flash_error(
            'You can only manage your own grounds.',
            'This action was for a court that isn\'t linked to your account.',
            'Use your dashboard to manage the courts assigned to you.',
            'manager/dashboard'
        );
    }
    redirect('manager/grounds');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['duplicate_ground'])) {
    verify_csrf();
    if (!$subStatus['active']) {
        set_flash_error(
            'You can\'t duplicate courts right now.',
            'Your subscription is ' . strtolower($subStatus['label']) . '.',
            'Renew your subscription with the platform to keep managing courts.',
            'manager/dashboard'
        );
        redirect('manager/grounds');
    }
    $id = (int)$_POST['duplicate_ground'];
    if (user_owns_ground($id)) {
        $stmt = $conn->prepare('SELECT * FROM grounds WHERE id = ? AND manager_id = ?');
        $stmt->bind_param('ii', $id, $_SESSION['user_id']);
        $stmt->execute();
        $g = $stmt->get_result()->fetch_assoc();
        if ($g) {
            $newName = $g['name'] . ' (copy)';
            $stmt = $conn->prepare(
                'INSERT INTO grounds (name, location, description, price_per_hour, discount_price, capacity, manager_id, is_active, open_time, close_time, slot_interval, price_weekend, address, court_number, latitude, longitude)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('sssddiiissidssdd', $newName, $g['location'], $g['description'], $g['price_per_hour'], $g['discount_price'], $g['capacity'], $g['manager_id'], $g['is_active'], $g['open_time'], $g['close_time'], $g['slot_interval'], $g['price_weekend'], $g['address'], $g['court_number'], $g['latitude'], $g['longitude']);
            if ($stmt->execute()) {
                $newId = (int)$stmt->insert_id;
                $imgStmt = $conn->prepare('SELECT * FROM ground_images WHERE ground_id = ?');
                $imgStmt->bind_param('i', $id);
                $imgStmt->execute();
                $images = $imgStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $imgStmt->close();
                if ($images) {
                    $ins = $conn->prepare('INSERT INTO ground_images (ground_id, image) VALUES (?, ?)');
                    $uploadDir = dirname(__DIR__) . '/uploads/grounds/';
                    foreach ($images as $img) {
                        $origFile = $uploadDir . basename($img['image']);
                        $ext = pathinfo($img['image'], PATHINFO_EXTENSION) ?: 'webp';
                        $newFilename = 'ground_' . $newId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
                        $destFile = $uploadDir . $newFilename;
                        if (is_file($origFile) && copy($origFile, $destFile)) {
                            $savedName = $newFilename;
                        } else {
                            $savedName = $img['image'];
                        }
                        $ins->bind_param('is', $newId, $savedName);
                        $ins->execute();
                    }
                    $ins->close();
                }
                // The copy inherits is_active, so say out loud whether players can see it yet.
                $copyVisibility = !empty($g['is_active']) ? 'Active — visible to players' : 'Inactive — hidden from players';
                set_flash('success', 'Court duplicated as "' . $newName . '" (' . $copyVisibility . '). You can now edit the copy.');
                redirect('manager/grounds?edit=' . $newId);
            } else {
                set_flash_error('Could not duplicate court.', 'Database error.', 'Try again.', 'manager/grounds');
            }
        } else {
            set_flash_error('Court not found.', 'It may have been deleted.', 'Check your courts list.', 'manager/grounds');
        }
    } else {
        set_flash_error('You can only duplicate your own grounds.', 'This action was for a court that isn\'t linked to your account.', 'Use your dashboard to manage the courts assigned to you.', 'manager/dashboard');
    }
    redirect('manager/grounds');
}

// Quick activate/deactivate from the My Courts cards. Same guards as the save
// handler (subscription + ownership); the flip itself is one atomic UPDATE.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_active'])) {
    verify_csrf();
    if (!$subStatus['active']) {
        set_flash_error(
            'You can\'t change court visibility right now.',
            'Your subscription is ' . strtolower($subStatus['label']) . '.',
            'Renew your subscription with the platform to keep managing courts.',
            'manager/dashboard'
        );
        redirect_self();
    }
    $id = (int)$_POST['toggle_active'];
    if (user_owns_ground($id)) {
        $stmt = $conn->prepare('UPDATE grounds SET is_active = 1 - is_active WHERE id = ? AND manager_id = ?');
        $stmt->bind_param('ii', $id, $_SESSION['user_id']);
        if ($stmt->execute() && $stmt->affected_rows > 0) {
            $nowStmt = $conn->prepare('SELECT name, is_active FROM grounds WHERE id = ? AND manager_id = ?');
            $nowStmt->bind_param('ii', $id, $_SESSION['user_id']);
            $nowStmt->execute();
            $nowGround = $nowStmt->get_result()->fetch_assoc();
            $gLabel = $nowGround ? $nowGround['name'] : 'Court';
            if ($nowGround && (int)$nowGround['is_active'] === 1) {
                set_flash('success', $gLabel . ' is now Active — visible and bookable for players.');
            } else {
                set_flash('success', $gLabel . ' is now Inactive — hidden from players.');
            }
        } else {
            set_flash('error', 'Could not change court visibility.');
        }
    } else {
        set_flash_error(
            'You can only manage your own grounds.',
            'This action was for a court that isn\'t linked to your account.',
            'Use your dashboard to manage the courts assigned to you.',
            'manager/dashboard'
        );
    }
    redirect_self();
}

// Block / unblock a whole date on a court (blocked_dates table).
// Serves two callers: the calendar's fetch() (expects JSON) and the plain
// JS-off forms on the same panel (expect a PRG redirect back to the editor).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_block'])) {
    verify_csrf();
    $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $blockJson = function (array $payload) use ($isAjax) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($payload);
            exit;
        }
        return null;
    };
    $blockFail = function (string $what, ?string $why = null) use ($blockJson, $isAjax) {
        if ($isAjax) {
            $blockJson(['ok' => false, 'error' => $what . ($why ? ' ' . $why : '')]);
        }
        set_flash_error($what, $why, 'Pick another date and try again.', 'manager/grounds');
        redirect_self();
    };

    $groundId = (int)($_POST['ground_id'] ?? 0);
    $blockDate = trim((string)($_POST['block_date'] ?? ''));

    if ($groundId <= 0 || !user_owns_ground($groundId)) {
        $blockFail('You can only block dates on your own grounds.', 'This court isn\'t linked to your account.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $blockDate)
        || DateTime::createFromFormat('Y-m-d', $blockDate)->format('Y-m-d') !== $blockDate) {
        $blockFail('That date looks invalid.', 'Use the calendar or a YYYY-MM-DD date.');
    }
    $today = date('Y-m-d');
    $maxBlock = date('Y-m-d', strtotime('+6 months'));
    if ($blockDate < $today) {
        $blockFail('You can\'t block a date in the past.', 'Blocking starts from today.');
    }
    if ($blockDate > $maxBlock) {
        $blockFail('You can only block dates up to 6 months ahead.', '');
    }

    $chk = $conn->prepare('SELECT id FROM blocked_dates WHERE ground_id = ? AND block_date = ?');
    $chk->bind_param('is', $groundId, $blockDate);
    $chk->execute();
    $existing = $chk->get_result()->fetch_assoc();

    if ($existing) {
        $del = $conn->prepare('DELETE FROM blocked_dates WHERE ground_id = ? AND block_date = ?');
        $del->bind_param('is', $groundId, $blockDate);
        $del->execute();
        $nowBlocked = false;
    } else {
        // INSERT IGNORE: the (ground_id, block_date) unique key is the guard, so
        // a double-click can never produce a duplicate row.
        $ins = $conn->prepare('INSERT IGNORE INTO blocked_dates (ground_id, block_date, note) VALUES (?, ?, \'\')');
        $ins->bind_param('is', $groundId, $blockDate);
        $ins->execute();
        $nowBlocked = true;
    }

    if ($isAjax) {
        $blockJson(['ok' => true, 'date' => $blockDate, 'blocked' => $nowBlocked]);
    }
    set_flash('success', $nowBlocked
        ? date('D, M j', strtotime($blockDate)) . ' is now blocked — players can\'t book it.'
        : date('D, M j', strtotime($blockDate)) . ' is unblocked and bookable again.');
    // JS-off form round-trip: land back on the Blocked tab, not Details
    // (redirect_self() resubmits the POST URL, which carries no fragment).
    redirect('manager/grounds?edit=' . $groundId . '#blocked');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_ground_core'])) {
    verify_csrf();
    if (!$subStatus['active']) {
        set_flash_error(
            'You can\'t add or edit courts right now.',
            'Your subscription is ' . strtolower($subStatus['label']) . '.',
            'Renew your subscription with the platform to keep managing courts.',
            'manager/dashboard'
        );
        redirect('manager/grounds');
    }
    $name = trim($_POST['name'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = (float)($_POST['price_per_hour'] ?? 0);
    $discount_price = $_POST['discount_price'] !== '' ? (float)$_POST['discount_price'] : null;
    $capacity = (int)($_POST['capacity'] ?? 10);
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    $open_time = trim($_POST['open_time'] ?? '08:00');
    $close_time = trim($_POST['close_time'] ?? '22:00');
    $slot_interval = (int)($_POST['slot_interval'] ?? 60);
    $price_weekend = $_POST['price_weekend'] !== '' ? (float)$_POST['price_weekend'] : null;
    $address = trim($_POST['address'] ?? '');
    $court_number = trim($_POST['court_number'] ?? '') !== '' ? trim($_POST['court_number']) : null;
    $latitude = ($_POST['latitude'] ?? '') !== '' ? (float)$_POST['latitude'] : null;
    $longitude = ($_POST['longitude'] ?? '') !== '' ? (float)$_POST['longitude'] : null;
    $id = (int)($_POST['id'] ?? 0);

    if ($name === '') {
        $errors['name'] = 'Enter a name for this court.';
    }
    if ($location === '') {
        $errors['location'] = 'Enter where this court is located.';
    }
    if ($price <= 0) {
        $errors['price_per_hour'] = 'Price must be greater than zero.';
    }
    if ($discount_price !== null && ($discount_price <= 0 || $discount_price >= $price)) {
        $errors['discount_price'] = 'Discount price must be between 0 and the regular price.';
    }
    if ($capacity < 1) {
        $errors['capacity'] = 'Capacity must be at least 1 player.';
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $open_time) || !preg_match('/^\d{2}:\d{2}$/', $close_time)) {
        $errors['open_time'] = 'Opening and closing times must use HH:MM format.';
    } else {
        $openM = (int)substr($open_time, 0, 2) * 60 + (int)substr($open_time, 3, 2);
        $closeM = (int)substr($close_time, 0, 2) * 60 + (int)substr($close_time, 3, 2);
        if ($openM >= $closeM) {
            $errors['close_time'] = 'Closing time must be after opening time.';
        }
    }
    if ($price_weekend !== null && $price_weekend <= 0) {
        $errors['price_weekend'] = 'Weekend price must be greater than zero.';
    }
    if (!in_array($slot_interval, [30, 60], true)) {
        $slot_interval = 60;
    }

    // Check if required details are filled before allowing tab switch
// This is checked client-side, but we also ensure PHP doesn't save with empty required fields
if (!$errors) {
        // An explicit id must belong to this manager. Never fall through to INSERT here,
        // otherwise posting someone else's court id silently creates a junk court.
        if ($id > 0 && !user_owns_ground($id)) {
            set_flash_error(
                'You can only edit your own courts.',
                'That court is not linked to your account.',
                'Manage the courts from your own list instead.',
                'manager/grounds'
            );
            redirect('manager/grounds');
        }
        if ($id > 0) {
            $stmt = $conn->prepare(
                'UPDATE grounds SET name = ?, location = ?, description = ?, price_per_hour = ?, discount_price = ?, capacity = ?, is_active = ?, open_time = ?, close_time = ?, slot_interval = ?, price_weekend = ?, address = ?, court_number = ?, latitude = ?, longitude = ? WHERE id = ? AND manager_id = ?'
            );
            $stmt->bind_param('sssddiissidssddii', $name, $location, $description, $price, $discount_price, $capacity, $is_active, $open_time, $close_time, $slot_interval, $price_weekend, $address, $court_number, $latitude, $longitude, $id, $_SESSION['user_id']);
            $msg = 'Court updated.';
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO grounds (name, location, description, price_per_hour, discount_price, capacity, manager_id, is_active, open_time, close_time, slot_interval, price_weekend, address, court_number, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('sssddiiissidssdd', $name, $location, $description, $price, $discount_price, $capacity, $_SESSION['user_id'], $is_active, $open_time, $close_time, $slot_interval, $price_weekend, $address, $court_number, $latitude, $longitude);
            $msg = 'Court added.';
        }
        if ($stmt->execute()) {
            if ($id === 0) {
                $new_id = (int)$conn->insert_id;
                [$uploaded, $failed] = save_ground_photos($new_id);
                $res = save_ground_qr($new_id);

                $parts = [];
                if ($uploaded > 0 && $failed > 0) {
                    $parts[] = $uploaded . ' photo(s) uploaded. ' . $failed . ' could not be saved.';
                } elseif ($uploaded > 0) {
                    $parts[] = $uploaded . ' photo(s) uploaded.';
                }
                if ($res['ok']) {
                    $parts[] = 'Payment QR code saved.';
                }
                if ($parts) {
                    set_flash('success', $msg . ' ' . implode(', ', $parts));
                }
                if (!$res['ok'] && $res['error'] !== null) {
                    set_flash_error(
                        'Could not save the payment QR code.',
                        $res['error'],
                        'Try a clear image of your payment QR code.',
                        'manager/grounds?edit=' . $new_id
                    );
                }
                redirect('manager/grounds?edit=' . $new_id);
            }
            set_flash('success', $msg);
            redirect('manager/grounds');
        } else {
            $errors['general'] = 'Could not save court.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_photo'])) {
    verify_csrf();
    $photo_id = (int)$_POST['delete_photo'];
    $ground_id = (int)($_POST['ground_id'] ?? 0);
    if (user_owns_ground($ground_id)) {
        $stmt = $conn->prepare('SELECT image FROM ground_images WHERE id = ? AND ground_id = ?');
        $stmt->bind_param('ii', $photo_id, $ground_id);
        $stmt->execute();
        $img = $stmt->get_result()->fetch_assoc();
        if ($img) {
            $stmt = $conn->prepare('DELETE FROM ground_images WHERE id = ?');
            $stmt->bind_param('i', $photo_id);
            $stmt->execute();
            $chkUsage = $conn->prepare('SELECT COUNT(*) AS c FROM ground_images WHERE image = ?');
            $chkUsage->bind_param('s', $img['image']);
            $chkUsage->execute();
            $inUse = (int)($chkUsage->get_result()->fetch_assoc()['c'] ?? 0);
            $chkUsage->close();
            if ($inUse === 0) {
                $path = __DIR__ . '/../uploads/grounds/' . basename($img['image']);
                if (is_file($path)) {
                    unlink($path);
                }
            }
            set_flash('success', 'Photo removed.');
        }
    }
    redirect('manager/grounds?edit=' . $ground_id . '#media');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_photos']) && !empty($editing)) {
    verify_csrf();
    $ground_id = (int)$editing['id'];
    [$uploaded, $failed] = save_ground_photos($ground_id);
    if ($uploaded > 0) {
        set_flash('success', $uploaded . ' photo(s) uploaded.');
    }
    if ($failed > 0) {
        set_flash_error(
            $failed . ' photo(s) could not be uploaded.',
            'Only JPG, PNG, WebP or GIF images are accepted.',
            'Convert the images to one of those formats and try again.',
            'manager/grounds?edit=' . $ground_id . '#media'
        );
    }
    redirect('manager/grounds?edit=' . $ground_id . '#media');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_qr']) && !empty($editing)) {
    verify_csrf();
    $ground_id = (int)$editing['id'];
    $res = save_ground_qr($ground_id);
    if ($res['ok']) {
        set_flash('success', 'Payment QR code saved.');
    } elseif ($res['error'] !== null) {
        set_flash_error(
            'Could not save the payment QR code.',
            $res['error'],
            'Try a clear image of your payment QR code.',
            'manager/grounds?edit=' . $ground_id . '#media'
        );
    }
    redirect('manager/grounds?edit=' . $ground_id . '#media');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_qr_ground'])) {
    verify_csrf();
    $ground_id = (int)$_POST['delete_qr_ground'];
    if (!user_owns_ground($ground_id)) {
        set_flash('error', 'You can only manage your own grounds.');
        redirect('manager/grounds');
    }
    $oldQr = ground_qr($ground_id);
    $stmt = $conn->prepare('UPDATE grounds SET payment_qr = \'\' WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $ground_id, $_SESSION['user_id']);
    $stmt->execute();
    if ($oldQr !== '') {
        $path = __DIR__ . '/../uploads/grounds/' . basename($oldQr);
        if (is_file($path)) {
            unlink($path);
        }
    }
    set_flash('success', 'Payment QR code removed.');
    redirect('manager/grounds?edit=' . $ground_id . '#media');
}




