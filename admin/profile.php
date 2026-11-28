<?php
session_start();
require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$message = "";
$msg_type = "";

// Active Tab ('profile' or 'password')
$currentTab = isset($_GET['tab']) ? strtolower(trim($_GET['tab'])) : 'profile';
if (!in_array($currentTab, ['profile', 'password'], true)) {
    $currentTab = 'profile';
}

// Kunin ang detalye ng user mula sa database
try {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id");
    $stmt->execute([':id' => $user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        session_destroy();
        header("Location: ../login.php");
        exit();
    }
} catch (PDOException $e) {
    error_log("Fetch user error: " . $e->getMessage());
    die("Database error occurred.");
}

// UPDATE PROFILE LOGIC
if (isset($_POST['update_profile'])) {
    $new_username = trim($_POST['username']);
    $fullname = trim($_POST['fullname'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone_number = trim($_POST['phone_number'] ?? '');
    $profile_image = $user['profile_image'] ?? ''; 

    // Logic para sa pag-remove ng Profile Picture
    if (isset($_POST['remove_profile_image']) && $_POST['remove_profile_image'] == '1') {
        $profile_image = ''; // Gagawing empty para bumalik sa default
    } 
    // Logic para sa pag-upload ng bagong picture (Base64 Encoding para manatili sa DB)
    elseif (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] === UPLOAD_ERR_OK) {
        $tmp = $_FILES['profile_image']['tmp_name'];
        if (!empty($tmp) && file_exists($tmp)) {
            $check_image = getimagesize($tmp);
            if ($check_image !== false) {
                $ext = strtolower(pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION));
                $allowed = ['jpg', 'jpeg', 'png', 'webp'];

                if (in_array($ext, $allowed)) {
                    $mime_type = mime_content_type($tmp);
                    $file_data = file_get_contents($tmp);
                    // I-save bilang Base64 Data URI o local path fallback
                    $profile_image = 'data:' . $mime_type . ';base64,' . base64_encode($file_data);
                }
            }
        }
    }

    try {
        $update_stmt = $pdo->prepare("UPDATE users SET username = :username, fullname = :fullname, email = :email, phone_number = :phone_number, profile_image = :image WHERE id = :id");
        $update_stmt->execute([
            ':username' => $new_username,
            ':fullname' => $fullname,
            ':email' => $email,
            ':phone_number' => $phone_number,
            ':image' => $profile_image,
            ':id' => $user_id
        ]);

        $_SESSION['username'] = $new_username; 
        if (!empty($fullname)) {
            $_SESSION['fullname'] = $fullname;
        }
        $message = "Profile updated successfully!";
        $msg_type = "success";

        // Refresh user data
        $stmt->execute([':id' => $user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $message = "Error updating profile: " . $e->getMessage();
        $msg_type = "danger";
    }
    $currentTab = 'profile';
}

// CHANGE PASSWORD LOGIC (Identical validation to Customer profile)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current_password = (string) ($_POST['current_password'] ?? '');
    $new_password     = (string) ($_POST['new_password'] ?? '');
    $confirm_password = (string) ($_POST['confirm_password'] ?? '');

    $hasExistingPassword = !empty($user['password']);

    if ($hasExistingPassword && empty($current_password)) {
        $message = "Please enter your current password.";
        $msg_type = "danger";
    } elseif ($hasExistingPassword && !password_verify($current_password, $user['password'])) {
        $message = "Current password is incorrect.";
        $msg_type = "danger";
    } elseif (strlen($new_password) < 8) {
        $message = "Password must be at least 8 characters long.";
        $msg_type = "danger";
    } elseif (!preg_match('/[A-Z]/', $new_password)) {
        $message = "Password must contain at least 1 uppercase letter (Aâ€“Z).";
        $msg_type = "danger";
    } elseif (!preg_match('/[a-z]/', $new_password)) {
        $message = "Password must contain at least 1 lowercase letter (aâ€“z).";
        $msg_type = "danger";
    } elseif (!preg_match('/[0-9]/', $new_password)) {
        $message = "Password must contain at least 1 number (0â€“9).";
        $msg_type = "danger";
    } elseif (!preg_match('/[\W_]/', $new_password)) {
        $message = "Password must contain at least 1 special character (!@#$%^&*).";
        $msg_type = "danger";
    } elseif (preg_match('/\s/', $new_password)) {
        $message = "Password cannot contain spaces.";
        $msg_type = "danger";
    } elseif ($new_password !== $confirm_password) {
        $message = "Passwords do not match.";
        $msg_type = "danger";
    } elseif ($hasExistingPassword && password_verify($new_password, $user['password'])) {
        $message = "New password must not match the current password.";
        $msg_type = "danger";
    } else {
        try {
            $hashedPassword = password_hash($new_password, PASSWORD_DEFAULT);
            $upd = $pdo->prepare("UPDATE users SET password = :password WHERE id = :id");
            $upd->execute([':password' => $hashedPassword, ':id' => $user_id]);
            $user['password'] = $hashedPassword;
            $message = "Your password has been changed successfully!";
            $msg_type = "success";
        } catch (PDOException $e) {
            error_log("Password update error: " . $e->getMessage());
            $message = "Failed to update password. Please try again.";
            $msg_type = "danger";
        }
    }
    $currentTab = 'password';
}

// Built-in Default Avatar (SVG Data URI - Hindi na kailangan ng physical file)
$default_avatar = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='100' height='100' viewBox='0 0 24 24' fill='%23001f4d'><path d='M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 3c1.66 0 3 1.34 3 3s-1.34 3-3 3-3-1.34-3-3 1.34-3 3-3zm0 14.2c-2.5 0-4.71-1.28-6-3.22.03-1.99 4-3.08 6-3.08 1.99 0 5.97 1.09 6 3.08-1.29 1.94-3.5 3.22-6 3.22z'/></svg>";

$user_display_photo = $default_avatar;

if (!empty($user['profile_image'])) {
    // Kung Base64
    if (stripos($user['profile_image'], 'data:image/') === 0) {
        $user_display_photo = $user['profile_image'];
    } 
    // Kung local file path at umiiral pa sa server
    else {
        $photo_path = __DIR__ . '/../' . $user['profile_image'];
        if (file_exists($photo_path)) {
            $user_display_photo = '../' . htmlspecialchars($user['profile_image']);
        }
    }
}

// Name to display on top
$display_name = !empty($user['fullname']) ? $user['fullname'] : $user['username'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile | Admin Dashboard</title>
    <link rel="icon" type="image/jpeg" href="../assets/logo.jpg?v=20261128">
    <link rel="shortcut icon" type="image/jpeg" href="../assets/logo.jpg?v=20261128">
    <link rel="apple-touch-icon" href="../assets/logo.jpg?v=20261128">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        body {
            background: #f4f6f9;
            margin: 0;
            overflow-x: hidden;
        }

        /* SIDEBAR */
        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: 260px;
            height: 100vh;
            background: #001f4d;
            padding: 20px;
            overflow-y: auto;
            z-index: 1040;
            display: flex;
            flex-direction: column;
            transition: transform 0.3s ease;
        }

        .sidebar h2 {
            color: white;
            text-align: center;
            font-weight: bold;
            margin-bottom: 40px;
            line-height: 1.3;
            font-size: 1.5rem;
        }

        .sidebar a {
            color: white;
            text-decoration: none;
            padding: 12px 14px;
            border-radius: 8px;
            margin-bottom: 8px;
            transition: 0.3s;
            font-size: 15px;
            display: block;
            font-weight: 500;
        }

        .sidebar a i {
            margin-right: 8px;
        }

        .sidebar a:hover {
            background: #0d6efd;
            padding-left: 20px;
        }

        .sidebar .active {
            background: #0d6efd;
        }

        .logout-section {
            margin-top: auto;
            padding-top: 15px;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
        }

        /* MAIN CONTENT */
        .main-content {
            margin-left: 260px;
            padding: 25px;
            min-height: 100vh;
            transition: margin 0.3s ease;
        }

        /* PROFILE CONTAINER */
        .profile-container {
            background: #001f4d;
            color: #fff;
            border-radius: 12px;
            padding: 35px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.15);
            width: 100%;
        }

        .profile-img-lg {
            width: 75px;
            height: 75px;
            object-fit: cover;
            border-radius: 50%;
            border: 2px solid #0d6efd;
            background-color: #fff;
        }

        /* Input fields container */
        .input-group-custom {
            position: relative;
        }

        .input-group-custom input {
            background-color: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.2);
            color: #fff;
            border-radius: 8px;
            padding-right: 95px;
            height: 48px;
        }

        .input-group-custom input:focus {
            background-color: rgba(255, 255, 255, 0.12);
            color: #fff;
            border-color: #0d6efd;
            box-shadow: none;
        }

        .edit-icon-btn {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #ffadb0;
            cursor: pointer;
            z-index: 10;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .edit-icon-btn:hover {
            color: #fff;
        }

        /* Password Checklist Styles for Dark Container */
        .password-checklist {
            list-style: none;
            padding-left: 0;
            margin-bottom: 0;
            font-size: 0.8rem;
            color: rgba(255, 255, 255, 0.6);
        }

        .password-checklist li {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 4px;
            transition: color 0.2s ease;
        }

        .password-checklist li::before {
            content: "â€¢";
            font-size: 1.1rem;
            line-height: 1;
        }

        .password-checklist li.valid {
            color: #20c997;
            font-weight: 500;
        }

        .password-checklist li.valid::before {
            content: "âœ“";
        }

        .password-checklist li.invalid {
            color: #ff6b6b;
        }

        .password-checklist li.invalid::before {
            content: "âœ•";
        }

        .profile-container .form-control {
            background-color: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.2);
            color: #fff;
            border-radius: 8px;
        }

        .profile-container .form-control:focus {
            background-color: rgba(255, 255, 255, 0.12);
            color: #fff;
            border-color: #0d6efd;
            box-shadow: none;
        }

        .profile-container .input-group .btn-outline-secondary {
            border-color: rgba(255, 255, 255, 0.2);
            color: #fff;
            background-color: rgba(255, 255, 255, 0.08);
        }

        .profile-container .input-group .btn-outline-secondary:hover {
            background-color: rgba(255, 255, 255, 0.2);
            color: #fff;
        }

        @media (max-width: 991.98px) {
            .sidebar {
                transform: translateX(-100%);
                width: 260px;
            }
            .sidebar.show {
                transform: translateX(0);
            }
            .main-content {
                margin-left: 0;
                padding: 15px;
            }
        }
    </style>
</head>

<body>

    <!-- Mobile Navbar -->
    <nav class="navbar navbar-dark bg-dark d-lg-none px-3">
        <span class="navbar-brand fw-bold fs-6"><i class="bi bi-person-badge me-2"></i>My Profile</span>
        <button class="btn btn-outline-light btn-sm" type="button" id="sidebarToggle">
            <i class="bi bi-list fs-4"></i>
        </button>
    </nav>

    <!-- Sidebar -->
    <div class="sidebar" id="appSidebar">
        <h2>Admin<br>Dashboard</h2>
        <a href="dashboard.php"><i class="bi bi-grid"></i> Dashboard</a>
        <a href="products.php"><i class="bi bi-box-seam"></i> Inventory</a>
        <a href="orders.php"><i class="bi bi-receipt"></i> Orders</a>
        <a href="ItemsRequest.php"><i class="bi bi-arrow-return-left"></i> Customer Service request</a>
        <a href="damageItems.php"><i class="bi bi-exclamation-triangle"></i> Damaged Items</a>
        <a href="profile.php" class="active"><i class="bi bi-person-badge"></i> My Profile</a>
        <div class="logout-section">
            <a href="../logout.php" class="text-danger" onclick="return appConfirmLink(event, this, 'Are you sure you want to log out?', { title: 'Log Out', confirmText: 'Yes, Log Out', variant: 'danger' })">
                <i class="bi bi-box-arrow-right"></i> Logout
            </a>
        </div>
    </div>

    <!-- Main Content Area -->
    <div class="main-content">
        <div class="container-fluid px-0">

            <?php if (!empty($message)): ?>
                <div class="alert alert-<?= $msg_type; ?> alert-dismissible fade show mb-4" role="alert">
                    <?= htmlspecialchars($message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <div class="profile-container">
                
                <!-- Header Section -->
                <div class="d-flex align-items-center gap-3 mb-4 pb-3 border-bottom border-light border-opacity-25">
                    <img src="<?= $user_display_photo; ?>" class="profile-img-lg shadow-sm" alt="Profile Picture">
                    <div>
                        <h4 class="fw-bold mb-1 text-white"><?= htmlspecialchars($display_name); ?></h4>
                        <p class="text-white-50 small mb-1">Manage your personal information and account security.</p>
                        <span class="badge bg-success text-white fw-bold px-2 py-1" style="font-size: 0.75rem;">Active Account</span>
                    </div>
                </div>

                <!-- Navigation Tabs -->
                <ul class="nav nav-pills mb-4 gap-2">
                    <li class="nav-item">
                        <a class="nav-link <?= $currentTab === 'profile' ? 'active bg-primary text-white' : 'text-white-50 border border-secondary'; ?> fw-semibold px-4" href="profile.php?tab=profile">
                            <i class="bi bi-person me-1"></i> Personal Information
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $currentTab === 'password' ? 'active bg-primary text-white' : 'text-white-50 border border-secondary'; ?> fw-semibold px-4" href="profile.php?tab=password">
                            <i class="bi bi-shield-lock me-1"></i> Change Password
                        </a>
                    </li>
                </ul>

                <?php if ($currentTab === 'password'): ?>
                    <!-- ================= TAB: CHANGE PASSWORD ================= -->
                    <div class="mb-4 pb-3 border-bottom border-light border-opacity-25">
                        <h5 class="fw-bold mb-1 text-white"><i class="bi bi-shield-lock me-2 text-primary"></i>Change Password</h5>
                        <p class="text-white-50 small mb-0">For your security, please follow our password complexity rules.</p>
                    </div>

                    <form action="" method="POST" autocomplete="off" style="max-width: 540px;">
                        <?php if (!empty($user['password'])): ?>
                            <div class="mb-3">
                                <label for="current_password" class="form-label small text-white-50 fw-semibold">Current Password <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="password" name="current_password" id="current_password" class="form-control" placeholder="Enter your current password" required>
                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePassVisibility('current_password', this)">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="mb-3">
                            <label for="new_password" class="form-label small text-white-50 fw-semibold">New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="password" name="new_password" id="new_password" class="form-control" placeholder="At least 8 characters" minlength="8" required>
                                <button class="btn btn-outline-secondary" type="button" onclick="togglePassVisibility('new_password', this)">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                            
                            <!-- Real-time Checklist Validation (identical to customer profile) -->
                            <ul class="password-checklist mt-2" id="newPasswordChecklist">
                                <li id="pwLenReq">At least 8 characters</li>
                                <li id="pwUpperReq">At least 1 uppercase letter (Aâ€“Z)</li>
                                <li id="pwLowerReq">At least 1 lowercase letter (aâ€“z)</li>
                                <li id="pwNumReq">At least 1 number (0â€“9)</li>
                                <li id="pwSpecReq">At least 1 special character (!@#$%^&*)</li>
                                <li id="pwSpaceReq">No spaces allowed</li>
                            </ul>
                        </div>

                        <div class="mb-4">
                            <label for="confirm_password" class="form-label small text-white-50 fw-semibold">Confirm New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="password" name="confirm_password" id="confirm_password" class="form-control" placeholder="Re-enter your new password" minlength="8" required>
                                <button class="btn btn-outline-secondary" type="button" onclick="togglePassVisibility('confirm_password', this)">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                            <div id="pwMatchFeedback" class="small mt-1 text-white-50"></div>
                        </div>

                        <div class="d-flex justify-content-start gap-2 pt-2">
                            <a href="profile.php?tab=profile" class="btn btn-outline-light px-4">Cancel</a>
                            <button type="submit" name="change_password" value="1" class="btn btn-primary px-4 fw-semibold">
                                <i class="bi bi-check2-circle me-1"></i> Update Password
                            </button>
                        </div>
                    </form>

                <?php else: ?>
                    <!-- ================= TAB: PERSONAL INFORMATION ================= -->
                    <form action="" method="POST" enctype="multipart/form-data">
                        <h5 class="fw-bold mb-3 fs-6 text-uppercase text-white-50">Personal Information</h5>

                        <div class="row">
                            <!-- Username -->
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50">Username</label>
                                <div class="input-group-custom">
                                    <input type="text" name="username" id="inputUsername" class="form-control" value="<?= htmlspecialchars($user['username']); ?>" readonly required>
                                    <button type="button" class="edit-icon-btn" onclick="enableField('inputUsername')">
                                        [edit]
                                    </button>
                                </div>
                            </div>

                            <!-- Full Name -->
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50">Full Name</label>
                                <div class="input-group-custom">
                                    <input type="text" name="fullname" id="inputFullname" class="form-control" value="<?= htmlspecialchars($user['fullname'] ?? ''); ?>" placeholder="Enter your full name" readonly>
                                    <button type="button" class="edit-icon-btn" onclick="enableField('inputFullname')">
                                        [edit]
                                    </button>
                                </div>
                            </div>

                            <!-- Email Address -->
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50">Email Address</label>
                                <div class="input-group-custom">
                                    <input type="email" name="email" id="inputEmail" class="form-control" value="<?= htmlspecialchars($user['email'] ?? ''); ?>" placeholder="Enter your email address" readonly>
                                    <button type="button" class="edit-icon-btn" onclick="enableField('inputEmail')">
                                        [edit]
                                    </button>
                                </div>
                            </div>

                            <!-- Contact Number -->
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50">Contact Number</label>
                                <div class="input-group-custom">
                                    <input type="text" name="phone_number" id="inputPhone" class="form-control" value="<?= htmlspecialchars($user['phone_number'] ?? ''); ?>" placeholder="09XXXXXXXXX" readonly>
                                    <button type="button" class="edit-icon-btn" onclick="enableField('inputPhone')">
                                        [edit]
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Change Profile Picture and Remove Option -->
                        <div class="mb-4">
                            <label class="form-label small text-white-50">Change Profile Picture</label>
                            <input type="file" name="profile_image" class="form-control text-white border-light border-opacity-25 mb-2" accept=".jpg, .jpeg, .png, .webp" style="height: auto; padding: 10px; background-color: rgba(255,255,255,0.08);">
                            
                            <!-- Checkbox para sa pag-remove ng profile picture papuntang default photo -->
                            <?php if (!empty($user['profile_image'])): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="remove_profile_image" value="1" id="removePhotoCheck">
                                    <label class="form-check-label small text-danger fw-bold" for="removePhotoCheck">
                                        Remove profile picture (revert to default)
                                    </label>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Account Role & Status Info (Read-only) -->
                        <div class="row g-2 mb-4 p-3 rounded border border-light border-opacity-25 text-white-50 small" style="background-color: rgba(0,0,0,0.2);">
                            <div class="col-6">
                                <strong>Account Role:</strong> <span class="text-info text-uppercase"><?= htmlspecialchars($user['role'] ?? 'Admin'); ?></span>
                            </div>
                            <div class="col-6">
                                <strong>Account ID:</strong> <span class="text-light">#<?= $user['id']; ?></span>
                            </div>
                        </div>

                        <!-- Save Changes Button -->
                        <button type="submit" name="update_profile" class="btn btn-light w-100 fw-bold py-2 shadow-sm">Save Changes</button>
                    </form>
                <?php endif; ?>

            </div>
        </div>
    </div>

    <script>
        function enableField(fieldId) {
            const field = document.getElementById(fieldId);
            field.removeAttribute('readonly');
            field.focus();
        }

        function togglePassVisibility(inputId, btn) {
            const input = document.getElementById(inputId);
            const icon = btn ? btn.querySelector('i') : null;
            if (!input) return;
            if (input.type === 'password') {
                input.type = 'text';
                if (icon) {
                    icon.classList.remove('bi-eye');
                    icon.classList.add('bi-eye-slash');
                }
            } else {
                input.type = 'password';
                if (icon) {
                    icon.classList.remove('bi-eye-slash');
                    icon.classList.add('bi-eye');
                }
            }
        }

        // Real-time password validation logic (identical to customer profile)
        const newPwInput = document.getElementById('new_password');
        const confirmPwInput = document.getElementById('confirm_password');
        if (newPwInput) {
            newPwInput.addEventListener('input', function() {
                const val = this.value;
                const setReq = (id, valid) => {
                    const el = document.getElementById(id);
                    if (!el) return;
                    el.className = valid ? 'valid' : 'invalid';
                };

                setReq('pwLenReq', val.length >= 8);
                setReq('pwUpperReq', /[A-Z]/.test(val));
                setReq('pwLowerReq', /[a-z]/.test(val));
                setReq('pwNumReq', /[0-9]/.test(val));
                setReq('pwSpecReq', /[\W_]/.test(val));
                setReq('pwSpaceReq', val.length > 0 && !/\s/.test(val));

                checkMatch();
            });
        }

        function checkMatch() {
            if (!confirmPwInput || !newPwInput) return;
            const matchEl = document.getElementById('pwMatchFeedback');
            if (!matchEl) return;
            if (confirmPwInput.value === '') {
                matchEl.textContent = '';
                matchEl.className = 'small mt-1 text-white-50';
            } else if (confirmPwInput.value === newPwInput.value) {
                matchEl.textContent = 'âœ“ Passwords match';
                matchEl.className = 'small mt-1 text-success fw-semibold';
            } else {
                matchEl.textContent = 'âœ• Passwords do not match';
                matchEl.className = 'small mt-1 text-danger fw-semibold';
            }
        }

        if (confirmPwInput) {
            confirmPwInput.addEventListener('input', checkMatch);
        }

        document.addEventListener("DOMContentLoaded", function () {
            const sidebarToggle = document.getElementById('sidebarToggle');
            const appSidebar = document.getElementById('appSidebar');
            if (sidebarToggle && appSidebar) {
                sidebarToggle.addEventListener('click', function () {
                    appSidebar.classList.toggle('show');
                });

                document.addEventListener('click', function (event) {
                    if (window.innerWidth < 992) {
                        if (!appSidebar.contains(event.target) && !sidebarToggle.contains(event.target)) {
                            appSidebar.classList.remove('show');
                        }
                    }
                });
            }
        });
    </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php require_once __DIR__ . '/../includes/app_modal.php'; ?>
</body>
</html>