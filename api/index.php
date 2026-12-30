<?php
// index.php - المنصة المتكاملة (الواجهة الأمامية + لوحة التحكم الجديدة)
session_start();

// ====== Railway / MySQL configuration ======
function getDB() {
    static $conn = null;
    if ($conn instanceof mysqli) return $conn;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $host = getenv('MYSQLHOST') ?: getenv('DB_HOST') ?: '127.0.0.1';
    $user = getenv('MYSQLUSER') ?: getenv('DB_USER') ?: 'root';
    $pass = getenv('MYSQLPASSWORD') ?: getenv('DB_PASSWORD') ?: '';
    $name = getenv('MYSQLDATABASE') ?: getenv('DB_NAME') ?: 'mashwary_volunteers';
    $port = (int)(getenv('MYSQLPORT') ?: getenv('DB_PORT') ?: 3306);
    try {
        $conn = new mysqli($host, $user, $pass, $name, $port);
        $conn->set_charset('utf8mb4');
        return $conn;
    } catch (Throwable $e) {
        error_log('Database connection failed: ' . $e->getMessage());
        http_response_code(500);
        die('تعذر الاتصال بقاعدة البيانات. راجع إعدادات قاعدة البيانات في الخادم.');
    }
}

// ====== التثبيت التلقائي للجداول ======
function installDatabase() {
    $conn = getDB();
    $tables = [
        "CREATE TABLE IF NOT EXISTS volunteers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(150) NOT NULL,
            national_id VARCHAR(20) UNIQUE NOT NULL,
            dob DATE,
            birth_governorate VARCHAR(100),
            volunteer_governorate VARCHAR(100),
            phone VARCHAR(20),
            motivation TEXT,
            id_image VARCHAR(255),
            cv_file VARCHAR(255),
            status ENUM('new','pending','interview','accepted','rejected') DEFAULT 'new',
            interview_date DATETIME,
            interview_notes TEXT,
            admin_notes TEXT,
            tracking_code VARCHAR(20) UNIQUE,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )",
        "CREATE TABLE IF NOT EXISTS admins (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) UNIQUE NOT NULL,
            password VARCHAR(255) NOT NULL,
            full_name VARCHAR(100),
            role ENUM('super_admin','admin','viewer','ambassador') DEFAULT 'viewer',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )",
        "CREATE TABLE IF NOT EXISTS activity_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admin_id INT,
            action VARCHAR(255),
            details TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )",
        "CREATE TABLE IF NOT EXISTS interviews (
            id INT AUTO_INCREMENT PRIMARY KEY,
            volunteer_id INT,
            admin_id INT,
            interview_date DATETIME,
            notes TEXT,
            status ENUM('scheduled','completed','cancelled') DEFAULT 'scheduled'
        )",
        "CREATE TABLE IF NOT EXISTS site_settings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            setting_key VARCHAR(100) UNIQUE,
            setting_value TEXT
        )"
    ];
    foreach ($tables as $sql) $conn->query($sql);
    $hashed = password_hash('admin123', PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT IGNORE INTO admins (username, password, full_name, role) VALUES (?, ?, ?, ?)");
    $username = 'admin'; $fullName = 'المدير العام'; $role = 'super_admin';
    $stmt->bind_param('ssss', $username, $hashed, $fullName, $role);
    $stmt->execute();
    $stmt->close();
    $dirs = ['uploads', 'uploads/id_images', 'uploads/cv_files', 'exports'];
    foreach ($dirs as $dir) if (!is_dir($dir)) @mkdir($dir, 0775, true);
}
installDatabase();

// ====== دوال المساعدة ======
function isLoggedIn() { return isset($_SESSION['admin_id']); }
function generateTrackingCode() {
    return 'MW-' . date('Y') . '-' . strtoupper(substr(uniqid(), -6));
}

function calculateAge($national_id) {
    if (strlen($national_id) < 14) return 0;
    $century = intval(substr($national_id, 0, 1));
    $year = intval(substr($national_id, 1, 2));
    if ($century == 2) $year += 1900;
    elseif ($century == 3) $year += 2000;
    else $year += 1900;
    $month = intval(substr($national_id, 3, 2));
    $day = intval(substr($national_id, 5, 2));
    $birth = mktime(0,0,0, $month, $day, $year);
    return floor((time() - $birth) / 31556926);
}

function extractGovernorate($national_id) {
    $govs = [
        '01'=>'القاهرة','02'=>'الإسكندرية','03'=>'بورسعيد','04'=>'السويس',
        '11'=>'دمياط','12'=>'الدقهلية','13'=>'الشرقية','14'=>'القليوبية',
        '15'=>'كفر الشيخ','16'=>'الغربية','17'=>'المنوفية','18'=>'البحيرة',
        '19'=>'الإسماعيلية','21'=>'الجيزة','22'=>'بني سويف','23'=>'الفيوم',
        '24'=>'المنيا','25'=>'أسيوط','26'=>'سوهاج','27'=>'قنا','28'=>'الأقصر',
        '29'=>'أسوان','32'=>'شمال سيناء','33'=>'جنوب سيناء'
    ];
    $code = substr($national_id, 7, 2);
    return $govs[$code] ?? 'غير معروف';
}

function extractDOB($national_id) {
    if (strlen($national_id) < 14) return null;
    $century = intval(substr($national_id, 0, 1));
    $year = intval(substr($national_id, 1, 2));
    if ($century == 2) $year += 1900;
    elseif ($century == 3) $year += 2000;
    else $year += 1900;
    $month = intval(substr($national_id, 3, 2));
    $day = intval(substr($national_id, 5, 2));
    return sprintf("%04d-%02d-%02d", $year, $month, $day);
}

function extractGender($national_id) {
    if (strlen($national_id) < 14) return 'غير محدد';
    $gender = intval(substr($national_id, 12, 1));
    return $gender % 2 == 0 ? 'أنثى' : 'ذكر';
}

// ====== معالجة AJAX ======
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    $conn = getDB();
    
    // تسجيل متطوع
    if ($_POST['action'] == 'register') {
        $full_name = $_POST['full_name'];
        $national_id = $_POST['national_id'];
        $phone = $_POST['phone'];
        $motivation = $_POST['motivation'];
        $volunteer_governorate = $_POST['volunteer_governorate'];
        
        $age = calculateAge($national_id);
        if ($age < 17) {
            echo json_encode(['success' => false, 'message' => 'عذراً، يجب أن يكون العمر 17 سنة فأكثر']);
            exit;
        }
        
        $check = $conn->query("SELECT id FROM volunteers WHERE national_id = '$national_id'");
        if ($check->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'هذا الرقم القومي مسجل مسبقاً']);
            exit;
        }
        
        $dob = extractDOB($national_id);
        $birth_governorate = extractGovernorate($national_id);
        $tracking_code = generateTrackingCode();
        
        $id_image = $cv_file = '';
        if (isset($_FILES['id_image']) && $_FILES['id_image']['error'] == 0) {
            $ext = pathinfo($_FILES['id_image']['name'], PATHINFO_EXTENSION);
            $id_image = 'uploads/id_images/' . time() . '_' . $national_id . '.' . $ext;
            move_uploaded_file($_FILES['id_image']['tmp_name'], $id_image);
        }
        if (isset($_FILES['cv_file']) && $_FILES['cv_file']['error'] == 0) {
            $ext = pathinfo($_FILES['cv_file']['name'], PATHINFO_EXTENSION);
            $cv_file = 'uploads/cv_files/' . time() . '_' . $national_id . '.' . $ext;
            move_uploaded_file($_FILES['cv_file']['tmp_name'], $cv_file);
        }
        
        $stmt = $conn->prepare("INSERT INTO volunteers (full_name, national_id, dob, birth_governorate, volunteer_governorate, phone, motivation, id_image, cv_file, tracking_code) 
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssssssss", $full_name, $national_id, $dob, $birth_governorate, $volunteer_governorate, $phone, $motivation, $id_image, $cv_file, $tracking_code);
        
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'id' => $conn->insert_id, 'tracking_code' => $tracking_code, 'national_id' => $national_id]);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطأ: ' . $conn->error]);
        }
        $stmt->close();
        exit;
    }
    
    // تتبع الطلب
    if ($_POST['action'] == 'track') {
        $search = $_POST['search'];
        $stmt = $conn->prepare("SELECT * FROM volunteers WHERE national_id = ? OR phone = ? OR tracking_code = ? OR id = ?");
        $stmt->bind_param("ssss", $search, $search, $search, $search);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($row = $result->fetch_assoc()) {
            $status_text = ['new'=>'جديد','pending'=>'قيد الانتظار','interview'=>'مقابلة','accepted'=>'مقبول','rejected'=>'مرفوض'];
            echo json_encode([
                'found' => true, 'name' => $row['full_name'], 'national_id' => $row['national_id'],
                'phone' => $row['phone'], 'status' => $status_text[$row['status']],
                'status_raw' => $row['status'], 'tracking_code' => $row['tracking_code'],
                'interview_date' => $row['interview_date'] ? date('Y-m-d H:i', strtotime($row['interview_date'])) : 'لم يحدد',
                'notes' => $row['admin_notes'] ?: 'لا توجد ملاحظات',
                'governorate' => $row['birth_governorate'],
                'volunteer_governorate' => $row['volunteer_governorate'],
                'dob' => $row['dob'],
                'age' => calculateAge($row['national_id'])
            ]);
        } else {
            echo json_encode(['found' => false]);
        }
        $stmt->close();
        exit;
    }
    
    // AI Chat
    if ($_POST['action'] == 'ai_chat') {
        $message = $_POST['message'];
        $response = "🤖 مرحباً! أنا المساعد الذكي لمشواري. ";
        if (stripos($message, 'حالة') !== false || stripos($message, 'طلب') !== false || stripos($message, 'تتبع') !== false) {
            $response .= "📌 يمكنك تتبع طلبك باستخدام رقم التتبع أو الرقم القومي أو رقم الجوال.";
        } elseif (stripos($message, 'تسجيل') !== false || stripos($message, 'تقديم') !== false) {
            $response .= "📝 للتسجيل كمتطوع، اذهب إلى قسم 'تسجيل جديد' واملأ النموذج مع رفع المستندات.";
        } elseif (stripos($message, 'شروط') !== false || stripos($message, 'مطلوب') !== false) {
            $response .= "✅ شروط التطوع: العمر 17 سنة فأكثر، تقديم بطاقة قومية سارية، اجتياز المقابلة.";
        } else {
            $response .= "💡 كيف يمكنني مساعدتك؟ يمكنك السؤال عن: التسجيل، التتبع، الشروط، أو المقابلات.";
        }
        echo json_encode(['response' => $response]);
        exit;
    }
    
    // ====== إجراءات لوحة التحكم ======
    if (!isLoggedIn()) {
        echo json_encode(['error' => 'غير مصرح']);
        exit;
    }
    
    // جلب المتطوعين
    if ($_POST['action'] == 'get_volunteers') {
        $status = $_POST['status'] ?? '';
        $gov = $_POST['governorate'] ?? '';
        $search = $_POST['search'] ?? '';
        $sql = "SELECT * FROM volunteers WHERE 1=1";
        if ($status) $sql .= " AND status = '$status'";
        if ($gov) $sql .= " AND volunteer_governorate = '$gov'";
        if ($search) $sql .= " AND (full_name LIKE '%$search%' OR national_id LIKE '%$search%' OR phone LIKE '%$search%' OR tracking_code LIKE '%$search%')";
        $sql .= " ORDER BY created_at DESC";
        $result = $conn->query($sql);
        $data = [];
        while ($row = $result->fetch_assoc()) {
            $row['age'] = calculateAge($row['national_id']);
            $row['gender'] = extractGender($row['national_id']);
            $data[] = $row;
        }
        echo json_encode($data);
        exit;
    }
    
    // الحصول على إحصائيات
    if ($_POST['action'] == 'get_stats') {
        $stats = [
            'total' => $conn->query("SELECT COUNT(*) as c FROM volunteers")->fetch_assoc()['c'],
            'new' => $conn->query("SELECT COUNT(*) as c FROM volunteers WHERE status='new'")->fetch_assoc()['c'],
            'pending' => $conn->query("SELECT COUNT(*) as c FROM volunteers WHERE status='pending'")->fetch_assoc()['c'],
            'interview' => $conn->query("SELECT COUNT(*) as c FROM volunteers WHERE status='interview'")->fetch_assoc()['c'],
            'accepted' => $conn->query("SELECT COUNT(*) as c FROM volunteers WHERE status='accepted'")->fetch_assoc()['c'],
            'rejected' => $conn->query("SELECT COUNT(*) as c FROM volunteers WHERE status='rejected'")->fetch_assoc()['c'],
            'male' => 0, 'female' => 0
        ];
        $result = $conn->query("SELECT national_id FROM volunteers");
        while ($row = $result->fetch_assoc()) {
            if (extractGender($row['national_id']) == 'ذكر') $stats['male']++;
            else $stats['female']++;
        }
        echo json_encode($stats);
        exit;
    }
    
    // تحديث الحالة
    if ($_POST['action'] == 'update_status') {
        $id = $_POST['id']; $status = $_POST['status']; $notes = $_POST['notes'] ?? '';
        $conn->query("UPDATE volunteers SET status = '$status', admin_notes = '$notes' WHERE id = $id");
        $conn->query("INSERT INTO activity_log (admin_id, action, details) VALUES ({$_SESSION['admin_id']}, 'تحديث حالة', 'ID: $id -> $status')");
        echo json_encode(['success' => true]);
        exit;
    }
    
    // جدولة مقابلة
    if ($_POST['action'] == 'schedule_interview') {
        $id = $_POST['id']; $date = $_POST['interview_date']; $notes = $_POST['notes'] ?? '';
        $conn->query("UPDATE volunteers SET status = 'interview', interview_date = '$date', interview_notes = '$notes' WHERE id = $id");
        $conn->query("INSERT INTO interviews (volunteer_id, admin_id, interview_date, notes) VALUES ($id, {$_SESSION['admin_id']}, '$date', '$notes')");
        echo json_encode(['success' => true]);
        exit;
    }
    
    // جلب المحافظات
    if ($_POST['action'] == 'get_governorates') {
        $result = $conn->query("SELECT DISTINCT volunteer_governorate FROM volunteers WHERE volunteer_governorate IS NOT NULL AND volunteer_governorate != '' ORDER BY volunteer_governorate");
        $govs = [];
        while ($row = $result->fetch_assoc()) $govs[] = $row['volunteer_governorate'];
        echo json_encode($govs);
        exit;
    }
    
    // إضافة مشرف
    if ($_POST['action'] == 'add_admin') {
        $username = $_POST['username'];
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $full_name = $_POST['full_name'];
        $role = $_POST['role'] ?? 'viewer';
        $conn->query("INSERT INTO admins (username, password, full_name, role) VALUES ('$username', '$password', '$full_name', '$role')");
        echo json_encode(['success' => true]);
        exit;
    }
    
    // تغيير كلمة المرور
    if ($_POST['action'] == 'change_password') {
        $admin_id = $_SESSION['admin_id'];
        $old_password = $_POST['old_password'];
        $new_password = $_POST['new_password'];
        
        $result = $conn->query("SELECT password FROM admins WHERE id = $admin_id");
        $row = $result->fetch_assoc();
        if (password_verify($old_password, $row['password'])) {
            $new_hashed = password_hash($new_password, PASSWORD_DEFAULT);
            $conn->query("UPDATE admins SET password = '$new_hashed' WHERE id = $admin_id");
            echo json_encode(['success' => true, 'message' => 'تم تغيير كلمة المرور بنجاح']);
        } else {
            echo json_encode(['success' => false, 'message' => 'كلمة المرور القديمة غير صحيحة']);
        }
        exit;
    }
    
    // استيراد مشرفين
    if ($_POST['action'] == 'import_admins') {
        if (isset($_FILES['excel_file']) && $_FILES['excel_file']['error'] == 0) {
            $file = $_FILES['excel_file']['tmp_name'];
            $ext = pathinfo($_FILES['excel_file']['name'], PATHINFO_EXTENSION);
            
            if ($ext == 'csv') {
                $handle = fopen($file, 'r');
                $headers = fgetcsv($handle);
                $count = 0;
                while (($row = fgetcsv($handle)) !== FALSE) {
                    if (count($row) >= 3) {
                        $username = $row[0];
                        $password = password_hash($row[1], PASSWORD_DEFAULT);
                        $full_name = $row[2] ?? $username;
                        $role = (isset($row[3]) && in_array($row[3], ['admin', 'viewer', 'ambassador'])) ? $row[3] : 'viewer';
                        $conn->query("INSERT IGNORE INTO admins (username, password, full_name, role) VALUES ('$username', '$password', '$full_name', '$role')");
                        $count++;
                    }
                }
                fclose($handle);
                echo json_encode(['success' => true, 'message' => "تم استيراد $count مشرف بنجاح"]);
            } else {
                echo json_encode(['success' => false, 'message' => 'الرجاء رفع ملف CSV']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'لم يتم رفع ملف']);
        }
        exit;
    }
    
    // تصدير PDF
    if ($_POST['action'] == 'export_pdf') {
        $id = $_POST['id'];
        $result = $conn->query("SELECT * FROM volunteers WHERE id = $id");
        $data = $result->fetch_assoc();
        if ($data) {
            $data['age'] = calculateAge($data['national_id']);
            $data['gender'] = extractGender($data['national_id']);
            echo json_encode(['success' => true, 'data' => $data]);
        } else {
            echo json_encode(['success' => false, 'message' => 'لم يتم العثور على البيانات']);
        }
        exit;
    }
    
    // تصدير الكل
    if ($_POST['action'] == 'export_all_pdf') {
        $result = $conn->query("SELECT * FROM volunteers ORDER BY created_at DESC");
        $data = [];
        while ($row = $result->fetch_assoc()) {
            $row['age'] = calculateAge($row['national_id']);
            $row['gender'] = extractGender($row['national_id']);
            $data[] = $row;
        }
        echo json_encode(['success' => true, 'data' => $data, 'count' => count($data)]);
        exit;
    }
    
    // إعدادات الموقع
    if ($_POST['action'] == 'update_settings') {
        $settings = json_decode($_POST['settings'], true);
        foreach ($settings as $key => $value) {
            $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('$key', '$value') ON DUPLICATE KEY UPDATE setting_value = '$value'");
        }
        echo json_encode(['success' => true]);
        exit;
    }
    
    if ($_POST['action'] == 'get_settings') {
        $result = $conn->query("SELECT * FROM site_settings");
        $settings = [];
        while ($row = $result->fetch_assoc()) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        echo json_encode($settings);
        exit;
    }
}

// ====== تسجيل الدخول ======
if (isset($_POST['login'])) {
    $conn = getDB();
    $stmt = $conn->prepare("SELECT * FROM admins WHERE username = ?");
    $stmt->bind_param("s", $_POST['username']);
    $stmt->execute();
    if ($row = $stmt->get_result()->fetch_assoc()) {
        if (password_verify($_POST['password'], $row['password'])) {
            $_SESSION['admin_id'] = $row['id'];
            $_SESSION['admin_username'] = $row['username'];
            $_SESSION['admin_role'] = $row['role'];
            header('Location: ' . $_SERVER['PHP_SELF'] . '?admin=true');
            exit;
        }
    }
    $login_error = 'بيانات غير صحيحة';
}

if (isset($_GET['logout'])) { session_destroy(); header('Location: ' . $_SERVER['PHP_SELF']); exit; }

// ====== عرض صفحة تسجيل الدخول ======
if (isset($_GET['admin']) && !isLoggedIn()) {
    ?>
<!DOCTYPE html>
<html dir="rtl">
<head><meta charset="UTF-8"><title>تسجيل الدخول</title>
<link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Tajawal',sans-serif;}
body{background:linear-gradient(135deg,#0284c7,#0369a1);display:flex;justify-content:center;align-items:center;min-height:100vh;}
.login-box{background:white;padding:40px;border-radius:28px;max-width:400px;width:100%;box-shadow:0 30px 60px rgba(0,0,0,0.2);}
.login-box h2{text-align:center;color:#0284c7;margin-bottom:8px;}
.login-box p{text-align:center;color:#64748b;margin-bottom:25px;}
.login-box .logo-img{text-align:center;margin-bottom:20px;}
.login-box .logo-img i{font-size:60px;color:#f97316;}
input{width:100%;padding:12px 16px;border:2px solid #e2e8f0;border-radius:12px;margin-bottom:15px;transition:0.2s;}
input:focus{border-color:#0284c7;outline:none;box-shadow:0 0 0 3px rgba(2,132,199,0.1);}
.btn{width:100%;padding:14px;background:#0284c7;color:white;border:none;border-radius:12px;font-weight:700;cursor:pointer;transition:0.2s;}
.btn:hover{background:#0369a1;transform:scale(1.02);}
.error{background:#fef2f2;color:#dc2626;padding:10px;border-radius:10px;margin-bottom:15px;border-right:4px solid #dc2626;}
.toggle-password{cursor:pointer;position:relative;float:left;margin-top:-38px;margin-left:12px;color:#94a3b8;}
</style>
</head>
<body>
<div class="login-box">
    <div class="logo-img"><i class="fas fa-hands-helping"></i></div>
    <h2>لوحة التحكم</h2>
    <p>مشواري - إدارة المتطوعين</p>
    <?php if (isset($login_error)) echo "<div class='error'><i class='fas fa-exclamation-circle'></i> $login_error</div>"; ?>
    <form method="POST">
        <input type="text" name="username" placeholder="اسم المستخدم" required>
        <div style="position:relative;">
            <input type="password" name="password" id="password" placeholder="كلمة المرور" required>
            <span class="toggle-password" onclick="togglePassword()"><i class="fas fa-eye" id="eyeIcon"></i></span>
        </div>
        <button type="submit" name="login" class="btn"><i class="fas fa-sign-in-alt"></i> تسجيل الدخول</button>
    </form>
    <div style="text-align:center;margin-top:15px;color:#94a3b8;font-size:13px;">admin / admin123</div>
</div>
<script>
function togglePassword() {
    const pass = document.getElementById('password');
    const icon = document.getElementById('eyeIcon');
    if (pass.type === 'password') {
        pass.type = 'text';
        icon.className = 'fas fa-eye-slash';
    } else {
        pass.type = 'password';
        icon.className = 'fas fa-eye';
    }
}
</script>
</body>
</html>
    <?php exit; } ?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مشواري - منصة المتطوعين</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <style>
        *{margin:0;padding:0;box-sizing:border-box;font-family:'Tajawal',sans-serif;}
        body{background:#f0f9ff;padding:15px;}
        
        /* ====== واجهة أمامية ====== */
        .app{max-width:1400px;margin:0 auto;}
        
        .top-bar{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;background:white;padding:15px 25px;border-radius:20px;box-shadow:0 4px 15px rgba(0,0,0,0.05);border:1px solid #e0f2fe;margin-bottom:20px;}
        .logo h1{font-size:22px;font-weight:900;color:#0284c7;display:flex;align-items:center;gap:10px;}
        .logo span{background:#f97316;color:white;padding:0 12px;border-radius:40px;font-size:12px;}
        .user-area{display:flex;gap:8px;flex-wrap:wrap;}
        .btn{background:#0284c7;color:white;border:none;padding:8px 18px;border-radius:40px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px;text-decoration:none;transition:0.2s;}
        .btn:hover{transform:scale(1.03);box-shadow:0 4px 15px rgba(2,132,199,0.2);}
        .btn-outline{background:transparent;color:#0284c7;border:1.5px solid #0284c7;}
        .btn-outline:hover{background:#0284c7;color:white;}
        .btn-orange{background:#f97316;}
        .btn-orange:hover{background:#c2410c;}
        .btn-green{background:#10b981;}
        .btn-green:hover{background:#059669;}
        .btn-red{background:#ef4444;}
        .btn-red:hover{background:#dc2626;}
        .btn-sm{padding:5px 14px;font-size:12px;}
        
        .section{display:none;animation:fadeIn 0.3s;}
        .section.active{display:block;}
        @keyframes fadeIn{from{opacity:0;transform:translateY(10px);}to{opacity:1;transform:translateY(0);}}
        
        .welcome-hero{background:linear-gradient(135deg,#0284c7,#0369a1);color:white;padding:25px;border-radius:20px;margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:15px;}
        .welcome-hero h2{font-size:24px;}
        .welcome-hero .badge{background:rgba(255,255,255,0.2);padding:6px 18px;border-radius:40px;font-size:13px;display:inline-flex;align-items:center;gap:8px;}
        
        .guide-panel{background:#f8fafc;border-radius:20px;padding:20px;border:1px solid #e2e8f0;}
        .step-indicators{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:16px;}
        .step-badge{background:#e2e8f0;padding:8px 16px;border-radius:30px;font-size:13px;font-weight:700;cursor:pointer;color:#475569;transition:0.2s;border:1px solid transparent;}
        .step-badge.active{background:#0284c7;color:white;box-shadow:0 4px 10px rgba(2,132,199,0.25);}
        .step-badge:hover{background:#cbd5e1;}
        .step-pane{display:none;animation:fade 0.25s;}
        .step-pane.active{display:block;}
        .nav-btns{display:flex;justify-content:space-between;margin-top:18px;}
        .nav-btns button{padding:8px 20px;border-radius:40px;font-weight:700;border:none;cursor:pointer;background:#e2e8f0;transition:0.2s;}
        .nav-btns .primary{background:#0284c7;color:white;}
        .nav-btns .primary:disabled{background:#94a3b8;cursor:not-allowed;}
        
        .form-card{background:white;border-radius:20px;padding:20px;border:1px solid #e0f2fe;}
        .form-group{margin-bottom:15px;}
        label{font-weight:600;font-size:13px;display:block;margin-bottom:4px;color:#334155;}
        input,select,textarea{width:100%;padding:10px 14px;border:1px solid #cbd5e1;border-radius:12px;font-size:13px;background:#fafcfc;transition:0.2s;}
        input:focus,select:focus,textarea:focus{border-color:#0284c7;outline:none;box-shadow:0 0 0 3px rgba(2,132,199,0.1);}
        .row2{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
        @media(max-width:600px){.row2{grid-template-columns:1fr;}}
        
        .track-card{background:linear-gradient(135deg,#f0f9ff,#e0f2fe);padding:25px;border-radius:16px;border:1px solid #7dd3fc;}
        .result-box{background:#ecfdf5;padding:15px;border-radius:12px;margin-top:12px;border-right:4px solid #10b981;display:none;}
        .result-box.error{background:#fef2f2;border-right-color:#ef4444;}
        .result-item{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid rgba(0,0,0,0.05);}
        .result-item .label{color:#64748b;}
        .result-item .value{font-weight:700;color:#0f172a;}
        
        .badge{padding:3px 12px;border-radius:30px;font-size:11px;font-weight:700;color:white;}
        .badge-new{background:#3b82f6;}
        .badge-pending{background:#f97316;}
        .badge-interview{background:#8b5cf6;}
        .badge-accepted{background:#10b981;}
        .badge-rejected{background:#ef4444;}
        
        /* ====== لوحة التحكم ====== */
        .dashboard{display:none;}
        .dashboard.active{display:block;}
        
        .stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin-bottom:20px;}
        .stat-card{background:white;border-radius:16px;padding:15px 18px;box-shadow:0 2px 10px rgba(0,0,0,0.04);border:1px solid #e0f2fe;transition:0.3s;cursor:pointer;}
        .stat-card:hover{transform:translateY(-3px);box-shadow:0 8px 25px rgba(0,0,0,0.06);}
        .stat-card .number{font-size:26px;font-weight:900;color:#0f172a;}
        .stat-card .label{font-size:12px;color:#64748b;}
        .stat-card .icon{font-size:24px;display:block;margin-bottom:4px;}
        .stat-card.primary .number{color:#0284c7;}
        .stat-card.success .number{color:#10b981;}
        .stat-card.warning .number{color:#f97316;}
        .stat-card.danger .number{color:#ef4444;}
        .stat-card.info .number{color:#8b5cf6;}
        
        .toolbar{background:white;border-radius:16px;padding:12px 18px;margin-bottom:15px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;border:1px solid #e0f2fe;}
        .toolbar .filters{display:flex;gap:8px;flex-wrap:wrap;}
        .toolbar .filters select,.toolbar .filters input{padding:6px 12px;border-radius:30px;border:1px solid #e2e8f0;font-size:13px;}
        
        .table-container{background:white;border-radius:16px;padding:15px;border:1px solid #e0f2fe;}
        .table-scroll{overflow-x:auto;max-height:450px;overflow-y:auto;}
        table{width:100%;border-collapse:collapse;font-size:13px;}
        thead{position:sticky;top:0;z-index:10;}
        th{background:#f8fafc;padding:10px 12px;text-align:right;font-weight:700;border-bottom:2px solid #e2e8f0;}
        td{padding:8px 12px;border-bottom:1px solid #f1f5f9;}
        tr:hover{background:#f8fafc;}
        .status-badge{padding:3px 12px;border-radius:30px;font-size:11px;font-weight:700;color:white;display:inline-block;}
        .status-badge.new{background:#3b82f6;}
        .status-badge.pending{background:#f97316;}
        .status-badge.interview{background:#8b5cf6;}
        .status-badge.accepted{background:#10b981;}
        .status-badge.rejected{background:#ef4444;}
        .action-btns{display:flex;gap:4px;flex-wrap:wrap;}
        .action-btns button,.action-btns a{padding:4px 10px;border-radius:20px;border:none;font-size:11px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:4px;}
        .action-btns .view{background:#dbeafe;color:#0284c7;}
        .action-btns .view:hover{background:#0284c7;color:white;}
        .action-btns .edit{background:#fef3c7;color:#d97706;}
        .action-btns .edit:hover{background:#d97706;color:white;}
        
        .modal{position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);display:none;justify-content:center;align-items:center;z-index:999;animation:fadeIn 0.2s;}
        .modal-card{background:white;max-width:700px;width:95%;padding:25px;border-radius:24px;max-height:90vh;overflow-y:auto;}
        .modal-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:15px;padding-bottom:10px;border-bottom:2px solid #e0f2fe;}
        .modal-header h3{font-size:18px;color:#0f172a;display:flex;align-items:center;gap:10px;}
        .modal-header .close{background:none;border:none;font-size:24px;cursor:pointer;color:#94a3b8;}
        .modal-header .close:hover{color:#ef4444;}
        .flex{display:flex;gap:8px;flex-wrap:wrap;}
        .mt-2{margin-top:12px;}
        .text-muted{color:#64748b;font-size:13px;}
        .w-full{width:100%;}
        
        .chat-toggle{position:fixed;bottom:20px;right:20px;background:linear-gradient(135deg,#0284c7,#0369a1);color:white;border:none;border-radius:50%;width:60px;height:60px;font-size:24px;cursor:pointer;box-shadow:0 4px 15px rgba(2,132,199,0.3);z-index:998;transition:0.2s;}
        .chat-toggle:hover{transform:scale(1.1);}
        .chat-box{position:fixed;bottom:90px;right:20px;width:380px;max-width:90%;background:white;border-radius:20px;box-shadow:0 10px 40px rgba(0,0,0,0.15);border:1px solid #e0f2fe;z-index:999;display:none;max-height:500px;}
        .chat-header{background:linear-gradient(135deg,#0284c7,#0369a1);color:white;padding:12px 16px;border-radius:20px 20px 0 0;display:flex;justify-content:space-between;align-items:center;cursor:pointer;}
        .chat-body{height:280px;overflow-y:auto;padding:12px;background:#f8fafc;}
        .chat-input{display:flex;padding:8px;background:white;border-top:1px solid #e2e8f0;border-radius:0 0 20px 20px;}
        .chat-input input{flex:1;padding:8px 12px;border:1px solid #e2e8f0;border-radius:20px;font-size:13px;}
        .chat-input input:focus{outline:none;border-color:#0284c7;}
        .chat-input button{padding:8px 16px;border:none;background:#0284c7;color:white;border-radius:20px;margin-right:6px;cursor:pointer;}
        .msg{padding:10px 14px;border-radius:14px;margin-bottom:8px;max-width:85%;word-wrap:break-word;animation:msgIn 0.3s;}
        .msg.user{background:#0284c7;color:white;margin-right:auto;}
        .msg.bot{background:#e2e8f0;color:#1e293b;margin-left:auto;}
        @keyframes msgIn{from{opacity:0;transform:translateY(5px);}to{opacity:1;transform:translateY(0);}}
        
        .btn-block{width:100%;justify-content:center;}
        
        @media(max-width:768px){
            .top-bar{flex-direction:column;align-items:stretch;text-align:center;}
            .stats-grid{grid-template-columns:repeat(2,1fr);}
            .toolbar{flex-direction:column;align-items:stretch;}
            .welcome-hero{flex-direction:column;text-align:center;}
        }
    </style>
</head>
<body>

<div class="app">
    
    <!-- ====== الشريط العلوي ====== -->
    <div class="top-bar">
        <div class="logo">
            <h1><i class="fas fa-hands-helping" style="color:#f97316;"></i> مشواري <span>متطوع</span></h1>
        </div>
        <div class="user-area">
            <button class="btn btn-sm btn-outline" onclick="showSection('guide')"><i class="fas fa-book-open"></i> الدليل</button>
            <button class="btn btn-sm" onclick="showSection('register')"><i class="fas fa-user-plus"></i> تسجيل</button>
            <button class="btn btn-sm btn-orange" onclick="showSection('track')"><i class="fas fa-search"></i> تتبع</button>
            <?php if (isLoggedIn()): ?>
                <button class="btn btn-sm" onclick="showSection('admin')"><i class="fas fa-user-cog"></i> لوحة التحكم</button>
                <a href="?logout=1" class="btn btn-sm btn-red"><i class="fas fa-sign-out-alt"></i> خروج</a>
            <?php else: ?>
                <a href="?admin=true" class="btn btn-sm"><i class="fas fa-lock"></i> دخول</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- ====== الترحيب ====== -->
    <div class="welcome-hero">
        <div>
            <h2>مرحباً بك في مشواري</h2>
            <p style="margin-top:4px;">منصة متطوعي مشواري - نحو مستقبل أفضل للشباب المصري 🇪🇬</p>
        </div>
        <div>
            <span class="badge"><i class="fas fa-university"></i> وزارة الشباب والرياضة</span>
            <span class="badge" style="background:#f97316;"><i class="fas fa-star"></i> يونيسف</span>
        </div>
    </div>

    <!-- ====== SECTION: GUIDE ====== -->
    <div id="section-guide" class="section active">
        <div class="guide-panel">
            <div class="step-indicators" id="stepIndicators"></div>
            <div id="stepContent"></div>
            <div class="nav-btns">
                <button id="prevStep"><i class="fas fa-chevron-right"></i> السابقة</button>
                <span id="stepCounter" style="font-weight:700;color:#475569;">الخطوة 1 من 10</span>
                <button id="nextStep" class="primary">التالي <i class="fas fa-chevron-left"></i></button>
            </div>
        </div>
    </div>

    <!-- ====== SECTION: REGISTER ====== -->
    <div id="section-register" class="section">
        <div class="form-card">
            <h3><i class="fas fa-pen-alt" style="color:#0284c7;"></i> نموذج التقديم</h3>
            <form id="regForm" enctype="multipart/form-data">
                <div class="row2">
                    <div class="form-group"><label>الاسم رباعي *</label><input type="text" name="full_name" id="full_name" required></div>
                    <div class="form-group"><label>الرقم القومي *</label><input type="text" name="national_id" id="national_id" placeholder="14 رقم" required></div>
                </div>
                <div class="row2">
                    <div class="form-group"><label>تاريخ الميلاد</label><input type="text" id="dob_display" readonly style="background:#f1f5f9;"></div>
                    <div class="form-group"><label>محافظة الميلاد</label><input type="text" id="gov_display" readonly style="background:#f1f5f9;"></div>
                </div>
                <div class="row2">
                    <div class="form-group"><label>العمر</label><input type="text" id="age_display" readonly style="background:#f1f5f9;font-weight:700;"></div>
                    <div class="form-group"><label>محافظة التطوع</label>
                        <select name="volunteer_governorate" id="volunteer_governorate" required>
                            <option value="">اختر محافظة التطوع</option>
                            <option>القاهرة</option><option>الإسكندرية</option><option>الجيزة</option>
                            <option>الشرقية</option><option>الدقهلية</option><option>البحيرة</option>
                            <option>المنوفية</option><option>القليوبية</option><option>بني سويف</option>
                            <option>المنيا</option><option>أسيوط</option><option>سوهاج</option>
                            <option>قنا</option><option>الأقصر</option><option>أسوان</option>
                            <option>دمياط</option><option>كفر الشيخ</option><option>الغربية</option>
                            <option>الإسماعيلية</option><option>بورسعيد</option><option>السويس</option>
                            <option>شمال سيناء</option><option>جنوب سيناء</option>
                        </select>
                    </div>
                </div>
                <div class="form-group"><label>رقم الجوال *</label><input type="text" name="phone" id="phone" required></div>
                <div class="form-group"><label>الدافع للتطوع *</label><textarea name="motivation" id="motivation" rows="3" required></textarea></div>
                <div class="row2">
                    <div class="form-group"><label>صورة البطاقة *</label><input type="file" name="id_image" accept="image/*" required></div>
                    <div class="form-group"><label>السيرة الذاتية *</label><input type="file" name="cv_file" accept=".pdf,.doc,.docx" required></div>
                </div>
                <button type="submit" class="btn btn-green btn-block"><i class="fas fa-check"></i> تقديم الطلب</button>
            </form>
            <div id="regResult" class="result-box"></div>
        </div>
    </div>

    <!-- ====== SECTION: TRACK ====== -->
    <div id="section-track" class="section">
        <div class="track-card">
            <h4><i class="fas fa-search" style="color:#0284c7;"></i> تتبع طلبك</h4>
            <p class="text-muted">أدخل رقم التتبع أو الرقم القومي أو رقم الجوال</p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">
                <input type="text" id="trackInput" placeholder="رقم التتبع / البطاقة / الجوال" style="flex:1;">
                <button class="btn" id="trackBtn"><i class="fas fa-arrow-left"></i> بحث</button>
            </div>
            <div id="trackResult" class="result-box"></div>
        </div>
    </div>

    <!-- ====== SECTION: ADMIN (لوحة التحكم الجديدة) ====== -->
    <?php if (isLoggedIn()): ?>
    <div id="section-admin" class="section dashboard active">
        <!-- إحصائيات -->
        <div class="stats-grid" id="statsGrid">
            <div class="stat-card primary" onclick="filterBy('')">
                <span class="icon">📌</span>
                <div class="number" id="statTotal">0</div>
                <div class="label">إجمالي الطلبات</div>
            </div>
            <div class="stat-card" style="border-top:3px solid #3b82f6;" onclick="filterBy('new')">
                <span class="icon">🆕</span>
                <div class="number" id="statNew">0</div>
                <div class="label">جديد</div>
            </div>
            <div class="stat-card" style="border-top:3px solid #f97316;" onclick="filterBy('pending')">
                <span class="icon">⏳</span>
                <div class="number" id="statPending">0</div>
                <div class="label">قيد الانتظار</div>
            </div>
            <div class="stat-card" style="border-top:3px solid #8b5cf6;" onclick="filterBy('interview')">
                <span class="icon">📅</span>
                <div class="number" id="statInterview">0</div>
                <div class="label">مقابلة</div>
            </div>
            <div class="stat-card success" onclick="filterBy('accepted')">
                <span class="icon">✅</span>
                <div class="number" id="statAccepted">0</div>
                <div class="label">مقبول</div>
            </div>
            <div class="stat-card danger" onclick="filterBy('rejected')">
                <span class="icon">❌</span>
                <div class="number" id="statRejected">0</div>
                <div class="label">مرفوض</div>
            </div>
            <div class="stat-card info" onclick="filterBy('')">
                <span class="icon">👨</span>
                <div class="number" id="statMale">0</div>
                <div class="label">ذكور</div>
            </div>
            <div class="stat-card" style="border-top:3px solid #ec4899;" onclick="filterBy('')">
                <span class="icon">👩</span>
                <div class="number" id="statFemale">0</div>
                <div class="label">إناث</div>
            </div>
        </div>
        
        <!-- شريط الأدوات -->
        <div class="toolbar">
            <div class="filters">
                <select id="statusFilter" onchange="loadVolunteers()">
                    <option value="">📋 جميع الحالات</option>
                    <option value="new">🆕 جديد</option>
                    <option value="pending">⏳ قيد الانتظار</option>
                    <option value="interview">📅 مقابلة</option>
                    <option value="accepted">✅ مقبول</option>
                    <option value="rejected">❌ مرفوض</option>
                </select>
                <select id="govFilter" onchange="loadVolunteers()">
                    <option value="">📍 جميع المحافظات</option>
                </select>
                <input type="text" id="searchInput" placeholder="🔍 بحث..." style="min-width:130px;" onkeyup="loadVolunteers()">
            </div>
            <div class="flex">
                <button class="btn btn-sm btn-outline" onclick="loadVolunteers()"><i class="fas fa-sync"></i></button>
                <button class="btn btn-sm btn-orange" onclick="showAddAdmin()"><i class="fas fa-user-plus"></i></button>
                <button class="btn btn-sm btn-purple" onclick="showImportAdmin()"><i class="fas fa-file-import"></i></button>
                <button class="btn btn-sm btn-green" onclick="exportAllPDF()"><i class="fas fa-file-pdf"></i></button>
                <button class="btn btn-sm" onclick="showSettings()"><i class="fas fa-cog"></i></button>
                <button class="btn btn-sm btn-red" onclick="showChangePassword()"><i class="fas fa-key"></i></button>
            </div>
        </div>
        
        <!-- الجدول -->
        <div class="table-container">
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>#</th><th>الاسم</th><th>رقم التتبع</th>
                            <th>البطاقة</th><th>الجوال</th><th>محافظة التطوع</th>
                            <th>العمر</th><th>الجنس</th><th>الحالة</th><th>الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody id="adminTableBody">
                        <tr><td colspan="10" style="text-align:center;color:#94a3b8;padding:30px;">جاري التحميل...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ====== شات المساعد ====== -->
    <button class="chat-toggle" onclick="toggleChat()"><i class="fas fa-robot"></i></button>
    <div class="chat-box" id="chatBox">
        <div class="chat-header" onclick="toggleChat()">
            <span><i class="fas fa-robot"></i> المساعد الذكي</span>
            <span><i class="fas fa-times"></i></span>
        </div>
        <div class="chat-body" id="chatBody">
            <div class="msg bot">👋 مرحباً! أنا المساعد الذكي. كيف يمكنني مساعدتك؟</div>
        </div>
        <div class="chat-input">
            <input type="text" id="chatInput" placeholder="اسأل عن أي شيء..." onkeypress="if(event.key==='Enter') sendChat()">
            <button onclick="sendChat()"><i class="fas fa-paper-plane"></i></button>
        </div>
    </div>
</div>

<!-- ====== المودالات ====== -->
<div id="detailModal" class="modal"><div class="modal-card" id="modalContent"></div></div>

<div id="addAdminModal" class="modal">
    <div class="modal-card">
        <div class="modal-header">
            <h3><i class="fas fa-user-plus"></i> إضافة مشرف</h3>
            <button class="close" onclick="closeModal('addAdminModal')">&times;</button>
        </div>
        <form id="addAdminForm">
            <div style="margin-bottom:10px;"><label>اسم المستخدم</label><input type="text" name="username" required></div>
            <div style="margin-bottom:10px;"><label>كلمة المرور</label><input type="password" name="password" required></div>
            <div style="margin-bottom:10px;"><label>الاسم الكامل</label><input type="text" name="full_name"></div>
            <div style="margin-bottom:10px;"><label>الدور</label>
                <select name="role"><option value="viewer">عارض</option><option value="admin">مشرف</option><option value="ambassador">سفير</option></select>
            </div>
            <div class="flex">
                <button type="submit" class="btn btn-green"><i class="fas fa-save"></i> إضافة</button>
                <button type="button" class="btn btn-outline" onclick="closeModal('addAdminModal')">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<div id="importAdminModal" class="modal">
    <div class="modal-card">
        <div class="modal-header">
            <h3><i class="fas fa-file-import"></i> استيراد مشرفين</h3>
            <button class="close" onclick="closeModal('importAdminModal')">&times;</button>
        </div>
        <div style="background:#f8fafc;padding:15px;border-radius:12px;border:2px dashed #cbd5e1;margin-bottom:15px;">
            <p class="text-muted">قم برفع ملف CSV يحتوي على: اسم المستخدم، كلمة المرور، الاسم الكامل، الدور</p>
            <form id="importForm" enctype="multipart/form-data">
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:10px;">
                    <input type="file" name="excel_file" accept=".csv" required style="flex:1;">
                    <button type="submit" class="btn btn-orange"><i class="fas fa-upload"></i> رفع</button>
                </div>
            </form>
            <div id="importResult" style="display:none;margin-top:10px;padding:12px;border-radius:12px;"></div>
        </div>
        <button class="btn btn-outline" onclick="closeModal('importAdminModal')">إلغاء</button>
    </div>
</div>

<div id="settingsModal" class="modal">
    <div class="modal-card">
        <div class="modal-header">
            <h3><i class="fas fa-cog"></i> إعدادات الموقع</h3>
            <button class="close" onclick="closeModal('settingsModal')">&times;</button>
        </div>
        <form id="settingsForm">
            <div style="margin-bottom:10px;"><label>عنوان الموقع</label><input type="text" id="site_title"></div>
            <div style="margin-bottom:10px;"><label>نص الترحيب</label><textarea id="welcome_text" rows="2"></textarea></div>
            <div style="margin-bottom:10px;"><label>نص التذييل</label><input type="text" id="footer_text"></div>
            <div style="margin-bottom:10px;"><label>بريد الإدارة</label><input type="email" id="admin_email"></div>
            <div class="flex">
                <button type="submit" class="btn btn-orange"><i class="fas fa-save"></i> حفظ</button>
                <button type="button" class="btn btn-outline" onclick="closeModal('settingsModal')">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<div id="changePasswordModal" class="modal">
    <div class="modal-card">
        <div class="modal-header">
            <h3><i class="fas fa-key"></i> تغيير كلمة المرور</h3>
            <button class="close" onclick="closeModal('changePasswordModal')">&times;</button>
        </div>
        <form id="changePasswordForm">
            <div style="margin-bottom:10px;"><label>كلمة المرور القديمة</label><input type="password" id="old_password" required></div>
            <div style="margin-bottom:10px;"><label>كلمة المرور الجديدة</label><input type="password" id="new_password" required></div>
            <div style="margin-bottom:10px;"><label>تأكيد كلمة المرور</label><input type="password" id="confirm_password" required></div>
            <div class="flex">
                <button type="submit" class="btn btn-orange"><i class="fas fa-save"></i> تغيير</button>
                <button type="button" class="btn btn-outline" onclick="closeModal('changePasswordModal')">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<script>
// ====== بيانات الدليل ======
const steps = [
    { title: '🎯 الهوية والهدف', content: `<div class="alert-box">⚠️ مسودة تنظيمية مقترحة</div><p><strong>فكرة الدور:</strong> متطوعو مشواري ركيزة ميدانية لدعم الورش تحت إشراف السفير.</p><div class="card-grid"><div class="card-mini"><h5>🎯 الهدف العام</h5><p style="font-size:12px;">دور تنظيمي وتيسيري مساند.</p></div><div class="card-mini"><h5>👥 الفئة المستهدفة</h5><p style="font-size:12px;">شباب طموح مستوفٍ للشروط.</p></div></div>` },
    { title: '📝 شروط القبول', content: `<div class="alert-box" style="background:#f0fdf4;border-right-color:#10b981;">✅ <strong>شروط صارمة:</strong> السن 17+، بطاقة سارية، مقابلة شخصية</div><ul><li>📅 الحد الأدنى 17 عاماً</li><li>🪪 إرفاق صورة البطاقة</li><li>🗣️ اجتياز المقابلة</li></ul>` },
    { title: '💡 حقوق المتطوع', content: `<div class="alert-box" style="background:#f0f9ff;border-right-color:#0284c7;">⏳ <strong>المدة:</strong> 6 أشهر + شهادة خبرة</div><div class="card-grid"><div class="card-mini"><h5>🛡️ إشراف ودعم</h5></div><div class="card-mini"><h5>📚 تعلم مستمر</h5></div><div class="card-mini"><h5>🏆 شهادة خبرة</h5></div></div>` },
    { title: '⚙️ المسؤوليات', content: `<div class="card-grid"><div class="card-mini"><h5>⏳ قبل الورشة</h5><ul><li>حضور 20 دقيقة مبكراً</li><li>تجهيز القاعة</li></ul></div><div class="card-mini"><h5>🔄 أثناء الورشة</h5><ul><li>دعم المجموعات</li><li>تشجيع المشاركة</li></ul></div><div class="card-mini"><h5>✅ بعد الورشة</h5><ul><li>جمع نماذج التقييم</li><li>تقرير سريع</li></ul></div></div>` },
    { title: '🛡️ الحماية والسلوك', content: `<div class="alert-box">✨ القاعدة: كل تفاعل آمن ومحترم</div><table><tr><th>✅ المطلوب</th><th>❌ المرفوض</th></tr><tr><td>احترام الخصوصية</td><td>السخرية والتنمر</td></tr><tr><td>لغة مهنية</td><td>تلميحات غير لائقة</td></tr></table>` },
    { title: '⚖️ حدود الصلاحيات', content: `<table><tr><th>⚠️ المخالفة</th><th>⚙️ الإجراء</th></tr><tr><td>غياب متكرر</td><td>تنبيه + توجيه</td></tr><tr><td>تجاوز الصلاحيات</td><td>إيقاف مؤقت</td></tr></table>` },
    { title: '📊 التقييم والأداء', content: `<table><tr><th>المعيار</th><th>الوزن</th></tr><tr><td>الالتزام (6 أشهر)</td><td>20%</td></tr><tr><td>المهارة الفعلية</td><td>20%</td></tr><tr><td>الحماية</td><td>25%</td></tr><tr><td>العمل الجماعي</td><td>15%</td></tr><tr><td>التوثيق</td><td>20%</td></tr></table>` },
    { title: '✍️ إقرار وتعهد', content: `<ol><li>🪪 أقر بأن عمري 17+ وأرفقت البطاقة</li><li>⏳ ألتزم بـ 6 أشهر</li><li>🎯 أمتلك مهارة فعلية</li><li>🤝 ألتزم بالإشراف الكامل</li><li>💰 أمتنع عن جمع أموال</li><li>🛡️ أوافق على سياسات الحماية</li></ol>` },
    { title: '📢 إخطار التوزيع', content: `<div class="alert-box" style="background:#f0f9ff;">🏛️ إخطار: توزيع المتطوعين على السفراء</div><p>سيتم التواصل لتحديد المجموعات تحت إشراف مديرية الشباب.</p>` },
    { title: '📚 بطاقة ومراجع', content: `<div style="background:#e0f2fe;padding:14px;border-radius:12px;"><h5>⭐ بطاقة متطوع مشواري</h5><p>أدعم · أيسر · ألتزم 6 أشهر · أمتلك مهارة</p></div><ul><li>🌍 UNICEF Egypt</li><li>🤝 وزارة الشباب والرياضة</li></ul>` }
];

// ====== GUIDE ======
let currentStep = 0;
function renderGuide() {
    const indicators = document.getElementById('stepIndicators');
    indicators.innerHTML = steps.map((s,i) => `<span class="step-badge ${i===currentStep?'active':''}" onclick="goStep(${i})">${s.title}</span>`).join('');
    document.getElementById('stepContent').innerHTML = `<div class="pane-title">${steps[currentStep].title}</div>${steps[currentStep].content}`;
    document.getElementById('stepCounter').innerText = `الخطوة ${currentStep+1} من ${steps.length}`;
    document.getElementById('prevStep').disabled = currentStep===0;
    document.getElementById('nextStep').disabled = currentStep===steps.length-1;
}
window.goStep = (i) => { if(i>=0 && i<steps.length) { currentStep=i; renderGuide(); } };
document.getElementById('prevStep').addEventListener('click', ()=>{ if(currentStep>0) { currentStep--; renderGuide(); } });
document.getElementById('nextStep').addEventListener('click', ()=>{ if(currentStep<steps.length-1) { currentStep++; renderGuide(); } });

// ====== تبديل الأقسام ======
function showSection(section) {
    document.querySelectorAll('.section').forEach(el => el.classList.remove('active'));
    document.getElementById('section-'+section).classList.add('active');
    if (section === 'admin') { loadVolunteers(); loadStats(); }
}

// ====== استخراج البيانات من الرقم القومي ======
document.getElementById('national_id').addEventListener('input', function() {
    const id = this.value;
    if (id.length >= 14) {
        const century = parseInt(id.substring(0, 1));
        let year = parseInt(id.substring(1, 3));
        if (century == 2) year += 1900;
        else if (century == 3) year += 2000;
        else year += 1900;
        const month = parseInt(id.substring(3, 5));
        const day = parseInt(id.substring(5, 7));
        if (year >= 1900 && month >= 1 && month <= 12 && day >= 1 && day <= 31) {
            document.getElementById('dob_display').value = `${year}-${String(month).padStart(2,'0')}-${String(day).padStart(2,'0')}`;
        }
        const govs = {
            '01':'القاهرة','02':'الإسكندرية','03':'بورسعيد','04':'السويس',
            '11':'دمياط','12':'الدقهلية','13':'الشرقية','14':'القليوبية',
            '15':'كفر الشيخ','16':'الغربية','17':'المنوفية','18':'البحيرة',
            '19':'الإسماعيلية','21':'الجيزة','22':'بني سويف','23':'الفيوم',
            '24':'المنيا','25':'أسيوط','26':'سوهاج','27':'قنا','28':'الأقصر',
            '29':'أسوان','32':'شمال سيناء','33':'جنوب سيناء'
        };
        document.getElementById('gov_display').value = govs[id.substring(7,9)] || 'غير معروف';
        const age = calculateAge(id);
        const ageDisplay = document.getElementById('age_display');
        ageDisplay.value = age + ' سنة';
        ageDisplay.style.color = age < 17 ? 'red' : 'green';
        if (age < 17) ageDisplay.value += ' (⛔ غير مؤهل)';
        else ageDisplay.value += ' (✅ مؤهل)';
    }
});

function calculateAge(id) {
    if (id.length < 14) return 0;
    const century = parseInt(id.substring(0, 1));
    let year = parseInt(id.substring(1, 3));
    if (century == 2) year += 1900;
    else if (century == 3) year += 2000;
    else year += 1900;
    const month = parseInt(id.substring(3, 5));
    const day = parseInt(id.substring(5, 7));
    const birth = new Date(year, month-1, day);
    const now = new Date();
    let age = now.getFullYear() - birth.getFullYear();
    if (now.getMonth() < birth.getMonth() || (now.getMonth() === birth.getMonth() && now.getDate() < birth.getDate())) age--;
    return age;
}

// ====== REGISTER ======
document.getElementById('regForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    formData.append('action', 'register');
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        const result = document.getElementById('regResult');
        result.style.display = 'block';
        if (data.success) {
            result.className = 'result-box';
            result.innerHTML = `
                <strong>✅ تم التسجيل بنجاح!</strong><br>
                📋 رقم التتبع: <strong style="color:#0284c7;font-size:18px;">${data.tracking_code}</strong><br>
                🪪 الرقم القومي: ${data.national_id}<br>
                📌 سيتم التواصل معك قريباً.
            `;
            document.getElementById('regForm').reset();
            document.getElementById('dob_display').value = '';
            document.getElementById('gov_display').value = '';
            document.getElementById('age_display').value = '';
        } else {
            result.className = 'result-box error';
            result.innerHTML = '❌ ' + data.message;
        }
    });
});

// ====== TRACK ======
document.getElementById('trackBtn').addEventListener('click', function() {
    const search = document.getElementById('trackInput').value.trim();
    if (!search) { alert('الرجاء إدخال بيانات البحث'); return; }
    
    const formData = new FormData();
    formData.append('action', 'track');
    formData.append('search', search);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        const result = document.getElementById('trackResult');
        result.style.display = 'block';
        if (data.found) {
            result.className = 'result-box';
            result.innerHTML = `
                <div style="display:grid;gap:6px;">
                    <div class="result-item"><span class="label">👤 الاسم</span><span class="value">${data.name}</span></div>
                    <div class="result-item"><span class="label">🪪 الرقم القومي</span><span class="value">${data.national_id}</span></div>
                    <div class="result-item"><span class="label">📱 الجوال</span><span class="value">${data.phone}</span></div>
                    <div class="result-item"><span class="label">📍 محافظة الميلاد</span><span class="value">${data.governorate || 'غير معروف'}</span></div>
                    <div class="result-item"><span class="label">📍 محافظة التطوع</span><span class="value">${data.volunteer_governorate || 'غير محدد'}</span></div>
                    <div class="result-item"><span class="label">🎂 العمر</span><span class="value">${data.age || 'غير محدد'} سنة</span></div>
                    <div class="result-item"><span class="label">📌 الحالة</span><span class="value"><span class="badge badge-${data.status_raw}">${data.status}</span></span></div>
                    <div class="result-item"><span class="label">📅 موعد المقابلة</span><span class="value">${data.interview_date}</span></div>
                    <div class="result-item"><span class="label">📝 ملاحظات</span><span class="value">${data.notes}</span></div>
                </div>
            `;
        } else {
            result.className = 'result-box error';
            result.innerHTML = '❌ لم يتم العثور على طلب';
        }
    });
});

// ====== ADMIN FUNCTIONS ======
let currentVolunteerId = null;

function loadStats() {
    const formData = new FormData();
    formData.append('action', 'get_stats');
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        document.getElementById('statTotal').textContent = data.total || 0;
        document.getElementById('statNew').textContent = data.new || 0;
        document.getElementById('statPending').textContent = data.pending || 0;
        document.getElementById('statInterview').textContent = data.interview || 0;
        document.getElementById('statAccepted').textContent = data.accepted || 0;
        document.getElementById('statRejected').textContent = data.rejected || 0;
        document.getElementById('statMale').textContent = data.male || 0;
        document.getElementById('statFemale').textContent = data.female || 0;
    });
}

function loadVolunteers() {
    const status = document.getElementById('statusFilter').value;
    const gov = document.getElementById('govFilter').value;
    const search = document.getElementById('searchInput').value;
    const formData = new FormData();
    formData.append('action', 'get_volunteers');
    if (status) formData.append('status', status);
    if (gov) formData.append('governorate', gov);
    if (search) formData.append('search', search);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        const tbody = document.getElementById('adminTableBody');
        if (data.error) { tbody.innerHTML = `<tr><td colspan="10">${data.error}</td></tr>`; return; }
        if (data.length === 0) { tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;color:#94a3b8;padding:30px;">لا توجد طلبات</td></tr>'; return; }
        
        const statusMap = {'new':'جديد','pending':'قيد الانتظار','interview':'مقابلة','accepted':'مقبول','rejected':'مرفوض'};
        const classMap = {'new':'new','pending':'pending','interview':'interview','accepted':'accepted','rejected':'rejected'};
        
        tbody.innerHTML = data.map((v,i) => `
            <tr>
                <td>${i+1}</td>
                <td><strong>${v.full_name}</strong></td>
                <td><span style="color:#0284c7;font-weight:700;">${v.tracking_code || 'N/A'}</span></td>
                <td>${v.national_id}</td>
                <td>${v.phone}</td>
                <td>${v.volunteer_governorate || 'غير محدد'}</td>
                <td>${v.age || '?'} سنة</td>
                <td><span style="color:${v.gender === 'ذكر' ? '#0284c7' : '#ec4899'}">${v.gender || 'غير محدد'}</span></td>
                <td><span class="status-badge ${classMap[v.status] || 'new'}">${statusMap[v.status] || v.status}</span></td>
                <td>
                    <div class="action-btns">
                        <button class="view" onclick="showDetails(${v.id})"><i class="fas fa-eye"></i></button>
                        <button class="edit" onclick="showDetails(${v.id})"><i class="fas fa-edit"></i></button>
                        <button class="view" onclick="exportPDF(${v.id})"><i class="fas fa-file-pdf"></i></button>
                        ${v.id_image ? `<a href="${v.id_image}" target="_blank" class="view"><i class="fas fa-image"></i></a>` : ''}
                        ${v.cv_file ? `<a href="${v.cv_file}" target="_blank" class="view"><i class="fas fa-file-pdf"></i></a>` : ''}
                    </div>
                </td>
            </tr>
        `).join('');
        
        loadGovernorates();
    });
}

function loadGovernorates() {
    const formData = new FormData();
    formData.append('action', 'get_governorates');
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        const select = document.getElementById('govFilter');
        const currentVal = select.value;
        select.innerHTML = '<option value="">📍 جميع المحافظات</option>' + 
            data.map(g => `<option value="${g}" ${g===currentVal?'selected':''}>${g}</option>`).join('');
    });
}

function filterBy(status) {
    document.getElementById('statusFilter').value = status;
    loadVolunteers();
}

// ====== عرض التفاصيل ======
function showDetails(id) {
    currentVolunteerId = id;
    const formData = new FormData();
    formData.append('action', 'track');
    formData.append('search', id);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (!data.found) return;
        document.getElementById('modalContent').innerHTML = `
            <div class="modal-header">
                <h3><i class="fas fa-user-circle" style="color:#0284c7;"></i> تفاصيل المتقدم</h3>
                <button class="close" onclick="closeModal()">&times;</button>
            </div>
            <div style="display:grid;gap:6px;">
                <div class="result-item"><span class="label">👤 الاسم</span><span class="value">${data.name}</span></div>
                <div class="result-item"><span class="label">🪪 البطاقة</span><span class="value">${data.national_id}</span></div>
                <div class="result-item"><span class="label">📱 الجوال</span><span class="value">${data.phone}</span></div>
                <div class="result-item"><span class="label">📍 محافظة الميلاد</span><span class="value">${data.governorate || 'غير معروف'}</span></div>
                <div class="result-item"><span class="label">📍 محافظة التطوع</span><span class="value">${data.volunteer_governorate || 'غير محدد'}</span></div>
                <div class="result-item"><span class="label">🎂 العمر</span><span class="value">${data.age || 'غير محدد'} سنة</span></div>
                <div class="result-item"><span class="label">💬 الدافع</span><span class="value">${data.motivation || 'غير متوفر'}</span></div>
                <div class="result-item"><span class="label">📌 الحالة</span><span class="value"><span class="status-badge ${data.status_raw}">${data.status}</span></span></div>
                <div class="result-item"><span class="label">📅 موعد المقابلة</span><span class="value">${data.interview_date}</span></div>
                <div class="result-item"><span class="label">📝 ملاحظات</span><span class="value">${data.notes}</span></div>
            </div>
            <div class="flex mt-2">
                ${data.id_image ? `<a href="${data.id_image}" target="_blank" class="btn btn-sm btn-outline"><i class="fas fa-image"></i> البطاقة</a>` : ''}
                ${data.cv_file ? `<a href="${data.cv_file}" target="_blank" class="btn btn-sm btn-outline"><i class="fas fa-file-pdf"></i> السيرة</a>` : ''}
            </div>
            <div class="flex mt-2">
                <select id="statusSelect" style="padding:6px 12px;border-radius:30px;border:1px solid #e2e8f0;">
                    <option value="new">جديد</option>
                    <option value="pending">قيد الانتظار</option>
                    <option value="interview">مقابلة</option>
                    <option value="accepted">مقبول</option>
                    <option value="rejected">مرفوض</option>
                </select>
                <button class="btn btn-sm btn-green" onclick="updateStatus()"><i class="fas fa-check"></i> تطبيق</button>
                <button class="btn btn-sm btn-orange" onclick="showInterviewForm()"><i class="fas fa-calendar-plus"></i> مقابلة</button>
                <button class="btn btn-sm btn-green" onclick="exportPDF(currentVolunteerId)"><i class="fas fa-file-pdf"></i> PDF</button>
                <button class="btn btn-sm btn-outline" onclick="closeModal()">إغلاق</button>
            </div>
            <div id="interviewFormDiv" style="display:none;margin-top:10px;padding:12px;background:#f8fafc;border-radius:12px;">
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <input type="datetime-local" id="interviewDate" style="flex:1;">
                    <textarea id="interviewNotes" placeholder="ملاحظات" rows="2" style="flex:1;"></textarea>
                </div>
                <button class="btn btn-sm btn-block" style="margin-top:8px;" onclick="scheduleInterview()"><i class="fas fa-save"></i> حفظ</button>
            </div>
        `;
        document.getElementById('detailModal').style.display = 'flex';
        document.getElementById('interviewFormDiv').style.display = 'none';
    });
}

function showInterviewForm() {
    document.getElementById('interviewFormDiv').style.display = 'block';
}

function updateStatus() {
    const status = document.getElementById('statusSelect').value;
    const formData = new FormData();
    formData.append('action', 'update_status');
    formData.append('id', currentVolunteerId);
    formData.append('status', status);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) { alert('✅ تم تحديث الحالة'); closeModal(); loadVolunteers(); }
        else alert('❌ خطأ');
    });
}

function scheduleInterview() {
    const date = document.getElementById('interviewDate').value;
    const notes = document.getElementById('interviewNotes').value;
    if (!date) { alert('الرجاء تحديد التاريخ'); return; }
    
    const formData = new FormData();
    formData.append('action', 'schedule_interview');
    formData.append('id', currentVolunteerId);
    formData.append('interview_date', date);
    formData.append('notes', notes);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) { alert('✅ تم تحديد موعد المقابلة'); closeModal(); loadVolunteers(); }
        else alert('❌ خطأ');
    });
}

// ====== تصدير PDF ======
function exportPDF(id) {
    const formData = new FormData();
    formData.append('action', 'export_pdf');
    formData.append('id', id);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            const v = data.data;
            alert(`✅ تم تصدير PDF بنجاح\n\n📋 بيانات الطلب:\n👤 الاسم: ${v.full_name}\n🪪 البطاقة: ${v.national_id}\n📱 الجوال: ${v.phone}\n📍 محافظة التطوع: ${v.volunteer_governorate}\n🎂 العمر: ${v.age} سنة\n👤 الجنس: ${v.gender}\n📌 الحالة: ${v.status}`);
        } else {
            alert('❌ ' + data.message);
        }
    });
}

function exportAllPDF() {
    const formData = new FormData();
    formData.append('action', 'export_all_pdf');
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            alert(`✅ تم تصدير PDF بنجاح\n📊 عدد الطلبات: ${data.count}`);
        } else {
            alert('❌ خطأ في التصدير');
        }
    });
}

// ====== إضافة مشرف ======
function showAddAdmin() {
    document.getElementById('addAdminModal').style.display = 'flex';
}

document.getElementById('addAdminForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    formData.append('action', 'add_admin');
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) { alert('✅ تم إضافة المشرف'); closeModal('addAdminModal'); loadVolunteers(); }
        else alert('❌ خطأ');
    });
});

// ====== استيراد مشرفين ======
function showImportAdmin() {
    document.getElementById('importAdminModal').style.display = 'flex';
}

document.getElementById('importForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    formData.append('action', 'import_admins');
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        const result = document.getElementById('importResult');
        result.style.display = 'block';
        if (data.success) {
            result.style.background = '#ecfdf5';
            result.style.color = '#065f46';
            result.style.borderRight = '4px solid #10b981';
            result.innerHTML = '✅ ' + data.message;
            setTimeout(() => { closeModal('importAdminModal'); loadVolunteers(); }, 2000);
        } else {
            result.style.background = '#fef2f2';
            result.style.color = '#991b1b';
            result.style.borderRight = '4px solid #ef4444';
            result.innerHTML = '❌ ' + data.message;
        }
    });
});

// ====== تغيير كلمة المرور ======
function showChangePassword() {
    document.getElementById('changePasswordModal').style.display = 'flex';
}

document.getElementById('changePasswordForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const old_password = document.getElementById('old_password').value;
    const new_password = document.getElementById('new_password').value;
    const confirm_password = document.getElementById('confirm_password').value;
    
    if (new_password !== confirm_password) {
        alert('❌ كلمة المرور الجديدة وتأكيدها غير متطابقين');
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'change_password');
    formData.append('old_password', old_password);
    formData.append('new_password', new_password);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            alert('✅ ' + data.message);
            closeModal('changePasswordModal');
            document.getElementById('changePasswordForm').reset();
        } else {
            alert('❌ ' + data.message);
        }
    });
});

// ====== إعدادات الموقع ======
function showSettings() {
    document.getElementById('settingsModal').style.display = 'flex';
    const formData = new FormData();
    formData.append('action', 'get_settings');
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        document.getElementById('site_title').value = data.site_title || '';
        document.getElementById('welcome_text').value = data.welcome_text || '';
        document.getElementById('footer_text').value = data.footer_text || '';
        document.getElementById('admin_email').value = data.admin_email || '';
    });
}

document.getElementById('settingsForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const settings = {
        site_title: document.getElementById('site_title').value,
        welcome_text: document.getElementById('welcome_text').value,
        footer_text: document.getElementById('footer_text').value,
        admin_email: document.getElementById('admin_email').value
    };
    
    const formData = new FormData();
    formData.append('action', 'update_settings');
    formData.append('settings', JSON.stringify(settings));
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) { alert('✅ تم حفظ الإعدادات'); closeModal('settingsModal'); }
        else alert('❌ خطأ');
    });
});

// ====== شات المساعد ======
function toggleChat() {
    const box = document.getElementById('chatBox');
    box.style.display = box.style.display === 'none' ? 'block' : 'none';
}

function sendChat() {
    const input = document.getElementById('chatInput');
    const msg = input.value.trim();
    if (!msg) return;
    
    const body = document.getElementById('chatBody');
    body.innerHTML += `<div class="msg user">${msg}</div>`;
    input.value = '';
    body.scrollTop = body.scrollHeight;
    
    const formData = new FormData();
    formData.append('action', 'ai_chat');
    formData.append('message', msg);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        body.innerHTML += `<div class="msg bot">${data.response}</div>`;
        body.scrollTop = body.scrollHeight;
    });
}

// ====== إغلاق المودال ======
function closeModal(id) {
    document.getElementById(id || 'detailModal').style.display = 'none';
}
window.onclick = function(e) {
    if (e.target.classList.contains('modal')) e.target.style.display = 'none';
};

// ====== التحميل الأولي ======
renderGuide();
<?php if (isLoggedIn()): ?>
loadStats();
loadVolunteers();
<?php endif; ?>
</script>
</body>
</html>