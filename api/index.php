<?php
// index.php - المنصة المتكاملة (الواجهة الأمامية + لوحة التحكم الجديدة)
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
ini_set('session.use_strict_mode','1'); ini_set('session.cookie_httponly','1'); ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start(); if(empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));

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
        if ($host === '' || $user === '' || $name === '' || $port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid database configuration');
        }
        $conn = mysqli_init();
        $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $conn->real_connect($host, $user, $pass, $name, $port);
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
            id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(100) UNIQUE, setting_value TEXT
        )",
        "CREATE TABLE IF NOT EXISTS events (
            id INT AUTO_INCREMENT PRIMARY KEY,title VARCHAR(180) NOT NULL,description TEXT,governorate VARCHAR(100),location VARCHAR(180),starts_at DATETIME NOT NULL,ends_at DATETIME,capacity INT DEFAULT 0,created_by INT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX idx_events_start(starts_at)
        )",
        "CREATE TABLE IF NOT EXISTS attendance (
            id INT AUTO_INCREMENT PRIMARY KEY,event_id INT NOT NULL,volunteer_id INT NOT NULL,checked_in_at DATETIME NULL,checked_out_at DATETIME NULL,hours DECIMAL(6,2) DEFAULT 0,status ENUM('registered','checked_in','completed','absent') DEFAULT 'registered',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,UNIQUE KEY uq_event_volunteer(event_id,volunteer_id),INDEX idx_attendance_volunteer(volunteer_id)
        )",
        "CREATE TABLE IF NOT EXISTS training_modules (
            id INT AUTO_INCREMENT PRIMARY KEY,title VARCHAR(180) NOT NULL,description TEXT,content_url VARCHAR(500),passing_score INT DEFAULT 70,is_published TINYINT(1) DEFAULT 1,created_by INT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )",
        "CREATE TABLE IF NOT EXISTS training_enrollments (
            id INT AUTO_INCREMENT PRIMARY KEY,module_id INT NOT NULL,volunteer_id INT NOT NULL,score INT DEFAULT 0,status ENUM('enrolled','completed') DEFAULT 'enrolled',completed_at DATETIME NULL,UNIQUE KEY uq_training_volunteer(module_id,volunteer_id)
        )",
        "CREATE TABLE IF NOT EXISTS notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,title VARCHAR(180) NOT NULL,body TEXT,audience VARCHAR(40) DEFAULT 'all',created_by INT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )"
    ];
    foreach ($tables as $sql) $conn->query($sql);
    $adminUser=getenv('INITIAL_ADMIN_USERNAME') ?: ''; $adminPass=getenv('INITIAL_ADMIN_PASSWORD') ?: '';
    if($adminUser!=='' && strlen($adminPass)>=14){
        $existing=$conn->query("SELECT id,password FROM admins WHERE username='admin' LIMIT 1")->fetch_assoc();
        if($existing && password_verify('admin123',$existing['password'])){
            $hashed=password_hash($adminPass,PASSWORD_DEFAULT);$fullName='مدير المنصة';$role='super_admin';$id=(int)$existing['id'];
            $stmt=$conn->prepare("UPDATE admins SET username=?,password=?,full_name=?,role=? WHERE id=?");$stmt->bind_param('ssssi',$adminUser,$hashed,$fullName,$role,$id);$stmt->execute();$stmt->close();
        } elseif((int)$conn->query("SELECT COUNT(*) c FROM admins")->fetch_assoc()['c']===0){
            $hashed=password_hash($adminPass,PASSWORD_DEFAULT);$fullName='مدير المنصة';$role='super_admin';
            $stmt=$conn->prepare("INSERT INTO admins(username,password,full_name,role) VALUES(?,?,?,?)");$stmt->bind_param('ssss',$adminUser,$hashed,$fullName,$role);$stmt->execute();$stmt->close();
        }
    }
    $dirs = ['uploads', 'uploads/id_images', 'uploads/cv_files', 'exports'];
    foreach ($dirs as $dir) if (!is_dir($dir)) @mkdir($dir, 0775, true);
}
installDatabase();


// ====== Security helpers ======
function requireRole(array $roles=['super_admin','admin']) {
 if(!isLoggedIn() || !in_array($_SESSION['admin_role']??'', $roles, true)){http_response_code(403);echo json_encode(['success'=>false,'error'=>'ليس لديك صلاحية']);exit;}
}
function privateUploadDir(){ $d=dirname(__DIR__).'/private_uploads'; if(!is_dir($d))mkdir($d,0770,true); return $d; }
function savePrivateUpload(string $field,array $mimes,int $max,string $folder):string{
 if(!isset($_FILES[$field])||$_FILES[$field]['error']!==UPLOAD_ERR_OK)throw new RuntimeException('تعذر رفع الملف');
 $f=$_FILES[$field]; if($f['size']<1||$f['size']>$max)throw new RuntimeException('حجم الملف غير مسموح');
 $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
 if(!in_array($mime,$mimes,true))throw new RuntimeException('نوع الملف غير مسموح');
 $exts=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf','application/msword'=>'doc','application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx'];
 if(!isset($exts[$mime]))throw new RuntimeException('صيغة الملف غير مدعومة');
 $dir=privateUploadDir().'/'.$folder;if(!is_dir($dir))mkdir($dir,0770,true);
 $name=bin2hex(random_bytes(20)).'.'.$exts[$mime];if(!move_uploaded_file($f['tmp_name'],$dir.'/'.$name))throw new RuntimeException('فشل حفظ الملف');
 return $folder.'/'.$name;
}

// ====== دوال المساعدة ======
function isLoggedIn() { return isset($_SESSION['admin_id']); }
function generateTrackingCode() {
    return 'MW-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(5)));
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
    header('Content-Type: application/json; charset=utf-8');
    $sent=$_SERVER['HTTP_X_CSRF_TOKEN']??($_POST['csrf_token']??'');
    if(!hash_equals($_SESSION['csrf_token'],$sent)){http_response_code(419);echo json_encode(['success'=>false,'error'=>'انتهت صلاحية الطلب']);exit;}
    $conn = getDB();
    
    // تسجيل متطوع: تحقق من البيانات والملفات على الخادم
    if ($_POST['action'] == 'register') {
      try {
        $name=trim($_POST['full_name']??'');$nid=preg_replace('/\\D+/','',$_POST['national_id']??'');$phone=trim($_POST['phone']??'');$mot=trim($_POST['motivation']??'');$gov=trim($_POST['volunteer_governorate']??'');
        if(mb_strlen($name)<5||!preg_match('/^\\d{14}$/',$nid)||!preg_match('/^[0-9+()\\- ]{8,20}$/',$phone)||$gov==='')throw new RuntimeException('راجع الاسم والرقم القومي والهاتف والمحافظة');
        $dob=extractDOB($nid);$dt=DateTime::createFromFormat('Y-m-d',(string)$dob);if(!$dt||$dt->format('Y-m-d')!==$dob||$dt>new DateTime('today'))throw new RuntimeException('الرقم القومي غير صحيح');
        if(calculateAge($nid)<17)throw new RuntimeException('العمر المطلوب 17 سنة فأكثر');
        $ck=$conn->prepare("SELECT id FROM volunteers WHERE national_id=?");$ck->bind_param('s',$nid);$ck->execute();if($ck->get_result()->num_rows)throw new RuntimeException('الرقم القومي مسجل مسبقاً');
        $birth=extractGovernorate($nid);$tracking=generateTrackingCode();
        $idFile=savePrivateUpload('id_image',['image/jpeg','image/png','image/webp'],5242880,'id_images');
        $cvFile=savePrivateUpload('cv_file',['application/pdf','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document'],8388608,'cv_files');
        $st=$conn->prepare("INSERT INTO volunteers(full_name,national_id,dob,birth_governorate,volunteer_governorate,phone,motivation,id_image,cv_file,tracking_code) VALUES(?,?,?,?,?,?,?,?,?,?)");
        $st->bind_param('ssssssssss',$name,$nid,$dob,$birth,$gov,$phone,$mot,$idFile,$cvFile,$tracking);$st->execute();
        echo json_encode(['success'=>true,'id'=>$conn->insert_id,'tracking_code'=>$tracking],JSON_UNESCAPED_UNICODE);
      }catch(Throwable $e){http_response_code(422);echo json_encode(['success'=>false,'message'=>$e instanceof RuntimeException?$e->getMessage():'تعذر حفظ الطلب'],JSON_UNESCAPED_UNICODE);}
      exit;
    }
    
    // تتبع آمن: رقم التتبع فقط ولا يعرض بيانات حساسة
    if ($_POST['action'] == 'track') {
      $search=trim($_POST['search']??'');$st=$conn->prepare("SELECT full_name,status,tracking_code,interview_date FROM volunteers WHERE tracking_code=? LIMIT 1");$st->bind_param('s',$search);$st->execute();
      if($row=$st->get_result()->fetch_assoc()){$labels=['new'=>'جديد','pending'=>'قيد الانتظار','interview'=>'تم تحديد مقابلة','accepted'=>'مقبول','rejected'=>'غير مقبول'];echo json_encode(['found'=>true,'name'=>mb_substr($row['full_name'],0,1).'***','status'=>$labels[$row['status']]??'قيد المراجعة','status_raw'=>$row['status'],'tracking_code'=>$row['tracking_code'],'interview_date'=>$row['interview_date']?date('Y-m-d H:i',strtotime($row['interview_date'])):'لم يحدد'],JSON_UNESCAPED_UNICODE);}else echo json_encode(['found'=>false]);exit;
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
    
    if($_POST['action']==='get_public_announcements'){
        $rs=$conn->query("SELECT title,body,created_at FROM notifications WHERE audience='all' ORDER BY created_at DESC LIMIT 8");
        echo json_encode($rs->fetch_all(MYSQLI_ASSOC),JSON_UNESCAPED_UNICODE);exit;
    }
    // ====== إجراءات لوحة التحكم ======
    if (!isLoggedIn()) {
        echo json_encode(['error' => 'غير مصرح']);
        exit;
    }
    
    if($_POST['action']==='get_volunteer_detail'){
      requireRole(['super_admin','admin','ambassador','viewer']);$id=(int)($_POST['id']??0);$st=$conn->prepare("SELECT * FROM volunteers WHERE id=?");$st->bind_param('i',$id);$st->execute();$row=$st->get_result()->fetch_assoc();
      if($row){$row['age']=calculateAge($row['national_id']);$row['gender']=extractGender($row['national_id']);echo json_encode(['success'=>true,'data'=>$row],JSON_UNESCAPED_UNICODE);}else echo json_encode(['success'=>false]);exit;
    }
    if($_POST['action']==='get_events'){
      $rs=$conn->query("SELECT e.*,(SELECT COUNT(*) FROM attendance a WHERE a.event_id=e.id) attendee_count FROM events e ORDER BY e.starts_at DESC LIMIT 100");echo json_encode($rs->fetch_all(MYSQLI_ASSOC),JSON_UNESCAPED_UNICODE);exit;
    }
    if($_POST['action']==='create_event'){
      requireRole(['super_admin','admin']);$title=trim($_POST['title']??'');$desc=trim($_POST['description']??'');$gov=trim($_POST['governorate']??'');$loc=trim($_POST['location']??'');$start=str_replace('T',' ',trim($_POST['starts_at']??''));$end=trim($_POST['ends_at']??'');$end=$end!==''?str_replace('T',' ',$end):null;$cap=max(0,(int)($_POST['capacity']??0));
      if($title===''||$start===''){echo json_encode(['success'=>false,'message'=>'اسم الفعالية وتاريخها مطلوبان']);exit;}
      $admin=(int)$_SESSION['admin_id'];$st=$conn->prepare("INSERT INTO events(title,description,governorate,location,starts_at,ends_at,capacity,created_by) VALUES(?,?,?,?,?,?,?,?)");$st->bind_param('ssssssii',$title,$desc,$gov,$loc,$start,$end,$cap,$admin);$st->execute();echo json_encode(['success'=>true]);exit;
    }
    if($_POST['action']==='check_in'||$_POST['action']==='check_out'){
      requireRole(['super_admin','admin','ambassador']);$event=(int)($_POST['event_id']??0);$code=trim($_POST['tracking_code']??'');$st=$conn->prepare("SELECT id FROM volunteers WHERE tracking_code=? AND status='accepted'");$st->bind_param('s',$code);$st->execute();$vol=$st->get_result()->fetch_assoc();
      if(!$vol||!$event){echo json_encode(['success'=>false,'message'=>'رقم التتبع أو الفعالية غير صحيح']);exit;}$vid=(int)$vol['id'];
      if($_POST['action']==='check_in'){$st=$conn->prepare("INSERT INTO attendance(event_id,volunteer_id,checked_in_at,status) VALUES(?,?,NOW(),'checked_in') ON DUPLICATE KEY UPDATE checked_in_at=IF(status='completed',checked_in_at,NOW()),status=IF(status='completed',status,'checked_in')");$st->bind_param('ii',$event,$vid);$st->execute();echo json_encode(['success'=>true,'message'=>'تم تسجيل الحضور']);}
      else{$st=$conn->prepare("UPDATE attendance SET checked_out_at=NOW(),hours=ROUND(TIMESTAMPDIFF(MINUTE,checked_in_at,NOW())/60,2),status='completed' WHERE event_id=? AND volunteer_id=? AND status='checked_in'");$st->bind_param('ii',$event,$vid);$st->execute();echo json_encode(['success'=>$st->affected_rows>0,'message'=>$st->affected_rows?'تم تسجيل الانصراف وحساب الساعات':'لا يوجد حضور مفتوح']);}exit;
    }
    if($_POST['action']==='get_attendance'){
      $event=(int)($_POST['event_id']??0);$st=$conn->prepare("SELECT a.*,v.full_name,e.title event_title FROM attendance a JOIN volunteers v ON v.id=a.volunteer_id JOIN events e ON e.id=a.event_id WHERE (?=0 OR a.event_id=?) ORDER BY a.created_at DESC LIMIT 500");$st->bind_param('ii',$event,$event);$st->execute();echo json_encode($st->get_result()->fetch_all(MYSQLI_ASSOC),JSON_UNESCAPED_UNICODE);exit;
    }
    if($_POST['action']==='get_trainings'){
      $rs=$conn->query("SELECT t.*,(SELECT COUNT(*) FROM training_enrollments x WHERE x.module_id=t.id) enrolled_count FROM training_modules t ORDER BY t.created_at DESC");echo json_encode($rs->fetch_all(MYSQLI_ASSOC),JSON_UNESCAPED_UNICODE);exit;
    }
    if($_POST['action']==='create_training'){
      requireRole(['super_admin','admin']);$title=trim($_POST['title']??'');$desc=trim($_POST['description']??'');$url=trim($_POST['content_url']??'');$score=max(0,min(100,(int)($_POST['passing_score']??70)));if($title===''){echo json_encode(['success'=>false,'message'=>'عنوان التدريب مطلوب']);exit;}
      $admin=(int)$_SESSION['admin_id'];$st=$conn->prepare("INSERT INTO training_modules(title,description,content_url,passing_score,created_by) VALUES(?,?,?,?,?)");$st->bind_param('sssii',$title,$desc,$url,$score,$admin);$st->execute();echo json_encode(['success'=>true]);exit;
    }
    if($_POST['action']==='create_notification'){
      requireRole(['super_admin','admin']);$title=trim($_POST['title']??'');$body=trim($_POST['body']??'');$aud=trim($_POST['audience']??'all');if($title===''){echo json_encode(['success'=>false,'message'=>'عنوان الإعلان مطلوب']);exit;}$admin=(int)$_SESSION['admin_id'];$st=$conn->prepare("INSERT INTO notifications(title,body,audience,created_by) VALUES(?,?,?,?)");$st->bind_param('sssi',$title,$body,$aud,$admin);$st->execute();echo json_encode(['success'=>true]);exit;
    }
    if($_POST['action']==='get_notifications'){
      $rs=$conn->query("SELECT id,title,body,audience,created_at FROM notifications ORDER BY created_at DESC LIMIT 50");echo json_encode($rs->fetch_all(MYSQLI_ASSOC),JSON_UNESCAPED_UNICODE);exit;
    }
    
    // جلب المتطوعين
    if ($_POST['action'] == 'get_volunteers') {
        $status = $_POST['status'] ?? '';
        $gov = $_POST['governorate'] ?? '';
        $search = $_POST['search'] ?? '';
        $sql="SELECT id,full_name,national_id,phone,volunteer_governorate,status,tracking_code,created_at FROM volunteers WHERE 1=1";$types='';$params=[];
        if($status&&in_array($status,['new','pending','interview','accepted','rejected'],true)){$sql.=" AND status=?";$types.='s';$params[]=$status;}
        if($gov){$sql.=" AND volunteer_governorate=?";$types.='s';$params[]=$gov;}
        if($search){$sql.=" AND (full_name LIKE ? OR national_id LIKE ? OR phone LIKE ? OR tracking_code LIKE ?)";$types.='ssss';$like='%'.$search.'%';array_push($params,$like,$like,$like,$like);}
        $sql.=" ORDER BY created_at DESC LIMIT 500";$st=$conn->prepare($sql);if($types!=='')$st->bind_param($types,...$params);$st->execute();$result=$st->get_result();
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
            'male' => 0, 'female' => 0,
            'hours' => (float)$conn->query("SELECT COALESCE(SUM(hours),0) h FROM attendance")->fetch_assoc()['h'],
            'events' => (int)$conn->query("SELECT COUNT(*) c FROM events")->fetch_assoc()['c'],
            'attended' => (int)$conn->query("SELECT COUNT(*) c FROM attendance WHERE status='completed'")->fetch_assoc()['c']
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
        requireRole(['super_admin','admin']);$id=(int)($_POST['id']??0);$status=$_POST['status']??'';$notes=trim($_POST['notes']??'');if(!in_array($status,['new','pending','interview','accepted','rejected'],true)){echo json_encode(['success'=>false]);exit;}
        $st=$conn->prepare("UPDATE volunteers SET status=?,admin_notes=? WHERE id=?");$st->bind_param('ssi',$status,$notes,$id);$st->execute();$admin=(int)$_SESSION['admin_id'];$details="Volunteer #$id status=$status";$log=$conn->prepare("INSERT INTO activity_log(admin_id,action,details) VALUES(?,'تحديث حالة',?)");$log->bind_param('is',$admin,$details);$log->execute();
        echo json_encode(['success' => true]);
        exit;
    }
    
    // جدولة مقابلة
    if ($_POST['action'] == 'schedule_interview') {
        requireRole(['super_admin','admin']);$id=(int)($_POST['id']??0);$date=$_POST['interview_date']??'';$notes=trim($_POST['notes']??'');
        $dt=DateTime::createFromFormat('Y-m-d\\TH:i',$date);if(!$dt){echo json_encode(['success'=>false,'message'=>'موعد غير صحيح']);exit;}$sqlDate=$dt->format('Y-m-d H:i:s');
        $st=$conn->prepare("UPDATE volunteers SET status='interview',interview_date=?,interview_notes=? WHERE id=?");$st->bind_param('ssi',$sqlDate,$notes,$id);$st->execute();
        $admin=(int)$_SESSION['admin_id'];$ins=$conn->prepare("INSERT INTO interviews(volunteer_id,admin_id,interview_date,notes) VALUES(?,?,?,?)");$ins->bind_param('iiss',$id,$admin,$sqlDate,$notes);$ins->execute();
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
        requireRole(['super_admin']);$username=trim($_POST['username']??'');$plain=$_POST['password']??'';$full=trim($_POST['full_name']??'');$role=$_POST['role']??'viewer';
        if(!preg_match('/^[a-zA-Z0-9_.-]{4,40}$/',$username)||strlen($plain)<12||!in_array($role,['admin','viewer','ambassador'],true)){echo json_encode(['success'=>false,'message'=>'بيانات المشرف غير صحيحة']);exit;}
        $hash=password_hash($plain,PASSWORD_DEFAULT);$st=$conn->prepare("INSERT INTO admins(username,password,full_name,role) VALUES(?,?,?,?)");$st->bind_param('ssss',$username,$hash,$full,$role);$st->execute();echo json_encode(['success'=>true]);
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
                        $username=trim($row[0]);$plain=(string)$row[1];$password=password_hash($plain,PASSWORD_DEFAULT);$full_name=trim($row[2]??$username);
                        $role=(isset($row[3])&&in_array($row[3],['admin','viewer','ambassador'],true))?$row[3]:'viewer';
                        if(!preg_match('/^[a-zA-Z0-9_.-]{4,40}$/',$username)||strlen($plain)<12)continue;
                        $ins=$conn->prepare("INSERT IGNORE INTO admins(username,password,full_name,role) VALUES(?,?,?,?)");$ins->bind_param('ssss',$username,$password,$full_name,$role);$ins->execute();
                        if($ins->affected_rows>0)$count++;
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
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) { echo json_encode(['success' => false, 'message' => 'معرّف الطلب غير صحيح'], JSON_UNESCAPED_UNICODE); exit; }
        $stmt = $conn->prepare("SELECT * FROM volunteers WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_assoc();
        $stmt->close();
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
        requireRole(['super_admin']);if(!is_array($settings)){echo json_encode(['success'=>false]);exit;}
        $st=$conn->prepare("INSERT INTO site_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        foreach($settings as $key=>$value){$key=(string)$key;$value=(string)$value;$st->bind_param('ss',$key,$value);$st->execute();}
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
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) { http_response_code(419); exit('انتهت صلاحية النموذج، حدّث الصفحة.'); }
    $conn = getDB();
    $stmt = $conn->prepare("SELECT * FROM admins WHERE username = ?");
    $stmt->bind_param("s", $_POST['username']);
    $stmt->execute();
    if ($row = $stmt->get_result()->fetch_assoc()) {
        if (password_verify($_POST['password'], $row['password']) && !($row['username']==='admin' && password_verify('admin123',$row['password']))) {
            session_regenerate_id(true); $_SESSION['csrf_token']=bin2hex(random_bytes(32));
            $_SESSION['admin_id'] = $row['id'];
            $_SESSION['admin_username'] = $row['username'];
            $_SESSION['admin_role'] = $row['role'];
            header('Location: ' . $_SERVER['PHP_SELF'] . '?admin=true');
            exit;
        }
    }
    $login_error = 'بيانات غير صحيحة';
}

if(isset($_GET['logout'])&&hash_equals($_SESSION['csrf_token'],$_GET['token']??'')){$_SESSION=[];session_destroy();header('Location: '.$_SERVER['PHP_SELF']);exit;}

if(isset($_GET['download'])){
 if(!isLoggedIn()||!in_array($_SESSION['admin_role']??'', ['super_admin','admin'],true)){http_response_code(403);exit('غير مصرح');}
 $key=(string)$_GET['download'];if(!preg_match('#^(id_images|cv_files)/[a-f0-9]{40}\\.(jpg|png|webp|pdf|doc|docx)$#',$key)){http_response_code(404);exit;}
 $path=privateUploadDir().'/'.$key;if(!is_file($path)){http_response_code(404);exit;}
 $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path)?:'application/octet-stream';header('Content-Type: '.$mime);header('X-Content-Type-Options: nosniff');header('Content-Disposition: attachment; filename="'.basename($path).'"');header('Content-Length: '.filesize($path));readfile($path);exit;
}

// ====== عرض صفحة تسجيل الدخول ======
if (isset($_GET['admin']) && !isLoggedIn()) {
    ?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>تسجيل الدخول</title>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Cairo:wght@400;500;600;700;800;900&family=Tajawal:wght@400;500;700;800;900&display=swap" rel="stylesheet">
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
    <link rel="stylesheet" href="/assets/mesh-2027.css?v=20261231">
</head>
<body>
<div class="login-box">
    <div class="logo-img"><i class="fas fa-hands-helping"></i></div>
    <h2>لوحة التحكم</h2>
    <p>مشواري - إدارة المتطوعين</p>
    <?php if (isset($login_error)) echo "<div class='error'><i class='fas fa-exclamation-circle'></i> $login_error</div>"; ?>
    <form method="POST"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'],ENT_QUOTES,'UTF-8') ?>">
        <input type="text" name="username" placeholder="اسم المستخدم" required>
        <div style="position:relative;">
            <input type="password" name="password" id="password" placeholder="كلمة المرور" required>
            <span class="toggle-password" onclick="togglePassword()"><i class="fas fa-eye" id="eyeIcon"></i></span>
        </div>
        <button type="submit" name="login" class="btn"><i class="fas fa-sign-in-alt"></i> تسجيل الدخول</button>
    </form>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'],ENT_QUOTES,'UTF-8') ?>">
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
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Cairo:wght@400;500;600;700;800;900&family=Tajawal:wght@400;500;700;800;900&display=swap" rel="stylesheet">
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

:root{--navy:#12384b;--brand:#164258;--teal:#0e8a83;--orange:#ee5825;--cream:#fdf8ee;--line:#e4edf0}
body{background:radial-gradient(circle at 10% 0%,#e2f1f1 0,transparent 28%),#f4f7f8;padding:clamp(8px,2vw,24px);color:#173042}
.app{max-width:1480px}.top-bar{position:sticky;top:8px;z-index:50;border:1px solid #dce8eb;box-shadow:0 12px 36px rgba(18,56,75,.08)}
.logo h1{color:var(--brand)}.logo span{background:var(--orange)}.btn{background:var(--brand);border-radius:12px}.btn-orange{background:var(--orange)}.btn-green{background:var(--teal)}
.welcome-hero{background:linear-gradient(115deg,#12384b,#164258 58%,#237b79);border-radius:24px;padding:clamp(22px,4vw,42px);min-height:155px;box-shadow:0 18px 38px rgba(18,56,75,.15)}
.guide-panel,.form-card,.track-card,.table-container,.stat-card,.service-card{border:1px solid var(--line);box-shadow:0 10px 28px rgba(18,56,75,.055);border-radius:20px}
.stats-grid{gap:14px}.stat-card{padding:20px}.stat-card .number{color:var(--brand);font-size:30px}
.toolbar{border-radius:18px;border-color:var(--line)}.table-container{overflow:hidden}.table-scroll{max-height:520px}th{background:#edf4f5;color:var(--brand)}tr:hover{background:#f4faf9}
.services-panel{margin-top:22px}.services-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px}.services-heading h2{color:var(--brand);font-size:23px}.services-heading p{color:#6c7f8b;font-size:13px}.services-chip{background:#e2f1ef;color:#126c68;padding:7px 13px;border-radius:30px;font-size:12px;font-weight:800}
.services-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.service-card{background:#fff;padding:clamp(16px,2vw,24px);min-width:0}.service-card h3{color:var(--brand);margin-bottom:14px;display:flex;gap:9px;align-items:center}.service-card h3 i{color:var(--orange)}.service-form{display:grid;gap:10px}.service-form .btn{justify-content:center}.events-list{display:grid;gap:8px;margin-top:14px}.event-row{padding:11px 13px;border:1px solid var(--line);border-radius:12px;background:#fbfdfd;display:flex;justify-content:space-between;gap:10px;align-items:center}.event-row strong{color:var(--brand)}.event-row small{display:block;color:#6c7f8b;margin-top:4px}
@media(max-width:760px){.services-grid{grid-template-columns:1fr}.services-heading{align-items:flex-start;flex-direction:column}.top-bar{position:static}}
    
/* Meshwary 2027 visual system */
:root{
 --mw-bg:#FAFAFA;--mw-surface:#FFFFFF;--mw-elevated:#F4F4F5;--mw-border:#E4E4E7;
 --mw-text:#18181B;--mw-muted:#71717A;--mw-primary:#164258;--mw-primary-2:#245C78;
 --mw-accent:#0F766E;--mw-success:#16A34A;--mw-warning:#EA580C;
 --mw-shadow:0 12px 36px rgba(9,9,11,.07);--mw-radius:18px;
}
html{scroll-behavior:smooth}
body{background:var(--mw-bg);color:var(--mw-text);font-family:'IBM Plex Sans Arabic','Cairo','Tajawal',sans-serif;line-height:1.65}
.app{max-width:1480px;padding:8px}
.top-bar,.card,.stat-card,.guide-panel,.modal-content,.table-container,.content-card,.panel,.section-card{
 background:var(--mw-surface);border:1px solid var(--mw-border);border-radius:var(--mw-radius);box-shadow:var(--mw-shadow)
}
.top-bar{position:sticky;top:10px;z-index:20;backdrop-filter:blur(14px);padding:16px 22px}
.logo h1{color:var(--mw-primary);letter-spacing:-.4px}
.logo span{background:var(--mw-primary);color:#fff}
.welcome-hero{background:linear-gradient(120deg,#123B50 0%,#164258 55%,#245C78 100%);border:1px solid rgba(255,255,255,.12);box-shadow:0 18px 44px rgba(22,66,88,.18);border-radius:24px;padding:30px}
.btn{border-radius:12px;background:var(--mw-primary);padding:10px 18px;box-shadow:none}
.btn:hover{background:#0E3447;transform:translateY(-1px);box-shadow:0 8px 20px rgba(22,66,88,.16)}
.btn-outline{background:transparent;color:var(--mw-primary);border-color:var(--mw-primary)}
.btn-orange{background:#EA580C}.btn-green{background:#16A34A}
input,select,textarea{background:var(--mw-surface);color:var(--mw-text);border:1px solid var(--mw-border);border-radius:12px;min-height:44px;padding:10px 13px}
input:focus,select:focus,textarea:focus{outline:3px solid rgba(36,92,120,.15);border-color:var(--mw-primary)}
table{border-collapse:separate;border-spacing:0;width:100%;overflow:hidden;border-radius:14px}
th{background:var(--mw-elevated);color:var(--mw-primary);font-weight:800}
td,th{padding:12px 14px;border-bottom:1px solid var(--mw-border);text-align:right}
tr:last-child td{border-bottom:0}
.modal{backdrop-filter:blur(5px)}
.login-box{border:1px solid var(--mw-border);box-shadow:var(--mw-shadow);border-radius:24px}
.login-box h2{color:var(--mw-primary)}
:focus-visible{outline:3px solid #0F766E;outline-offset:2px}
@media(max-width:700px){
 body{padding:8px}.app{padding:0}.top-bar{position:static;padding:13px;border-radius:15px}
 .welcome-hero{padding:20px;border-radius:18px}.btn{max-width:100%}
}
@media(prefers-color-scheme:dark){
 :root{--mw-bg:#09090B;--mw-surface:#18181B;--mw-elevated:#27272A;--mw-border:#3F3F46;--mw-text:#FAFAFA;--mw-muted:#A1A1AA;--mw-primary:#67A9C5;--mw-primary-2:#8CC3D8;--mw-accent:#2DD4BF;--mw-success:#22C55E;--mw-shadow:0 14px 40px rgba(0,0,0,.28)}
 body{background:var(--mw-bg);color:var(--mw-text)}
 .top-bar,.card,.stat-card,.guide-panel,.modal-content,.table-container,.content-card,.panel,.section-card,.login-box{background:var(--mw-surface);color:var(--mw-text);border-color:var(--mw-border)}
 .logo h1,.login-box h2,.guide-panel h2,.guide-panel h3{color:var(--mw-primary)}
 .welcome-hero{background:linear-gradient(120deg,#102B39,#164258 58%,#245C78)}
 .guide-panel{background:var(--mw-elevated)}
 input,select,textarea{background:#202024;color:var(--mw-text);border-color:var(--mw-border)}
 th{background:var(--mw-elevated);color:#B7D9E8}
 td,th{border-color:var(--mw-border)}
 .login-box p,.text-muted{color:var(--mw-muted)}
}
</style>
    <link rel="stylesheet" href="/assets/mesh-2027.css?v=20261231">
    <meta name="theme-color" content="#12384b">
    <meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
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
            <button class="btn btn-sm btn-outline" onclick="showSection('news')"><i class="fas fa-bullhorn"></i> الإعلانات</button>
            <?php if (isLoggedIn()): ?>
                <button class="btn btn-sm" onclick="showSection('admin')"><i class="fas fa-user-cog"></i> لوحة التحكم</button>
                <a href="?logout=1&token=<?= urlencode($_SESSION['csrf_token']) ?>" class="btn btn-sm btn-red"><i class="fas fa-sign-out-alt"></i> خروج</a>
            <?php else: ?>
                <a href="?admin=true" class="btn btn-sm"><i class="fas fa-lock"></i> دخول</a>
            <?php endif; ?>
            <button type="button" id="themeToggle" aria-label="تغيير المظهر" title="تغيير المظهر"><i class="fas fa-moon"></i></button>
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
            <p class="text-muted">أدخل رقم التتبع الموجود في رسالة تأكيد التسجيل</p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">
                <input type="text" id="trackInput" placeholder="رقم التتبع MW-..." style="flex:1;">
                <button class="btn" id="trackBtn"><i class="fas fa-arrow-left"></i> بحث</button>
            </div>
            <div id="trackResult" class="result-box"></div>
        </div>
    </div>

    <div id="section-news" class="section">
        <div class="form-card">
            <h2 style="color:#164258;margin-bottom:8px;"><i class="fas fa-bullhorn"></i> إعلانات مشواري</h2>
            <p class="text-muted">آخر التنبيهات والإعلانات العامة للمتطوعين والسفراء.</p>
            <div id="publicNewsList" class="events-list"><p class="text-muted">جاري تحميل الإعلانات...</p></div>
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
                <span class="icon">👩</span><div class="number" id="statFemale">0</div><div class="label">إناث</div>
            </div>
            <div class="stat-card info"><span class="icon">⏱️</span><div class="number" id="statHours">0</div><div class="label">ساعات تطوع موثقة</div></div>
            <div class="stat-card primary"><span class="icon">📅</span><div class="number" id="statEvents">0</div><div class="label">الفعاليات</div></div>
            <div class="stat-card success"><span class="icon">🤝</span><div class="number" id="statAttendance">0</div><div class="label">حالات حضور مكتملة</div></div>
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
        <div class="services-panel">
          <div class="services-heading"><div><h2>الخدمات الرقمية</h2><p>إدارة الفعاليات والحضور والتدريب والإعلانات</p></div><span class="services-chip">لوحة تشغيل البرنامج</span></div>
          <div class="services-grid">
            <section class="service-card"><h3><i class="fas fa-calendar-alt"></i> إنشاء فعالية</h3><form id="eventForm" class="service-form">
              <input name="title" placeholder="اسم الفعالية" required><textarea name="description" placeholder="وصف مختصر"></textarea>
              <div class="row2"><input name="governorate" placeholder="المحافظة"><input name="location" placeholder="المكان"></div>
              <div class="row2"><label>البداية<input name="starts_at" type="datetime-local" required></label><label>النهاية<input name="ends_at" type="datetime-local"></label></div>
              <input name="capacity" type="number" min="0" placeholder="السعة"><button class="btn btn-green">حفظ الفعالية</button>
            </form><div id="eventsList" class="events-list"></div></section>
            <section class="service-card"><h3><i class="fas fa-qrcode"></i> الحضور والانصراف</h3><form id="attendanceForm" class="service-form">
              <select name="event_id" id="attendanceEvent" required><option value="">اختر الفعالية</option></select><input name="tracking_code" placeholder="رقم تتبع المتطوع المقبول" required>
              <div class="row2"><button class="btn btn-green" type="button" id="checkInBtn">تسجيل حضور</button><button class="btn btn-orange" type="button" id="checkOutBtn">تسجيل انصراف</button></div>
            </form><div id="attendanceResult" class="result-box"></div><div id="attendanceList" class="events-list"></div></section>
            <section class="service-card"><h3><i class="fas fa-graduation-cap"></i> مكتبة التدريب</h3><form id="trainingForm" class="service-form">
              <input name="title" placeholder="عنوان المادة التدريبية" required><textarea name="description" placeholder="وصف التدريب"></textarea><input name="content_url" type="url" placeholder="رابط المحتوى"><input name="passing_score" type="number" min="0" max="100" value="70"><button class="btn">إضافة مادة</button>
            </form><div id="trainingList" class="events-list"></div></section>
            <section class="service-card"><h3><i class="fas fa-bullhorn"></i> الإعلانات</h3><form id="notificationForm" class="service-form">
              <input name="title" placeholder="عنوان الإعلان" required><textarea name="body" placeholder="نص الإعلان" required></textarea><select name="audience"><option value="all">الجميع</option><option value="volunteers">المتطوعون</option><option value="ambassadors">السفراء</option><option value="trainers">المدربون</option></select><button class="btn btn-orange">نشر الإعلان</button>
            </form><div id="notificationsList" class="events-list"></div></section>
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
const csrfToken=<?= json_encode($_SESSION['csrf_token']) ?>;
const baseFetch=window.fetch.bind(window);
window.fetch=(url,opts={})=>{const h=new Headers(opts.headers||{});h.set('X-CSRF-Token',csrfToken);return baseFetch(url,{...opts,headers:h});};
function escapeHTML(v){return String(v??'').replace(/[&<>"']/g,ch=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));}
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
window.goStep = (i) => { if(i>=0 && i<steps.length) { currentStep=i; renderGuide();
loadPublicAnnouncements(); } };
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
                📌 احتفظ برقم التتبع لمتابعة حالة الطلب. لا تشارك مستنداتك أو رقمك القومي عبر روابط عامة.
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
                    <div class="result-item"><span class="label">👤 مقدم الطلب</span><span class="value">${escapeHTML(data.name)}</span></div>
                    <div class="result-item"><span class="label">📌 الحالة</span><span class="value"><span class="badge badge-${escapeHTML(data.status_raw)}">${escapeHTML(data.status)}</span></span></div>
                    <div class="result-item"><span class="label">📅 موعد المقابلة</span><span class="value">${escapeHTML(data.interview_date)}</span></div>
                    <div class="result-item"><span class="label">🔖 رقم التتبع</span><span class="value">${escapeHTML(data.tracking_code)}</span></div>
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
        document.getElementById('statHours').textContent = Number(data.hours || 0).toFixed(1);
        document.getElementById('statEvents').textContent = data.events || 0;
        document.getElementById('statAttendance').textContent = data.attended || 0;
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
                <td><strong>${escapeHTML(v.full_name)}</strong></td>
                <td><span style="color:#0284c7;font-weight:700;">${escapeHTML(v.tracking_code || 'N/A')}</span></td>
                <td>${v.national_id}</td>
                <td>${escapeHTML(v.phone)}</td>
                <td>${escapeHTML(v.volunteer_governorate || 'غير محدد')}</td>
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
    formData.append('action','get_volunteer_detail');
    formData.append('id',id);
    
    fetch(window.location.href, { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (!data.success || !data.data) return;
        data={...data,...data.data,name:data.data.full_name,status_raw:data.data.status};
        document.getElementById('modalContent').innerHTML = `
            <div class="modal-header">
                <h3><i class="fas fa-user-circle" style="color:#0284c7;"></i> تفاصيل المتقدم</h3>
                <button class="close" onclick="closeModal()">&times;</button>
            </div>
            <div style="display:grid;gap:6px;">
                <div class="result-item"><span class="label">👤 الاسم</span><span class="value">${escapeHTML(data.name)}</span></div>
                <div class="result-item"><span class="label">🪪 البطاقة</span><span class="value">${escapeHTML(data.national_id)}</span></div>
                <div class="result-item"><span class="label">📱 الجوال</span><span class="value">${escapeHTML(data.phone)}</span></div>
                <div class="result-item"><span class="label">📍 محافظة الميلاد</span><span class="value">${escapeHTML(data.birth_governorate || 'غير معروف')}</span></div>
                <div class="result-item"><span class="label">📍 محافظة التطوع</span><span class="value">${escapeHTML(data.volunteer_governorate || 'غير محدد')}</span></div>
                <div class="result-item"><span class="label">🎂 العمر</span><span class="value">${data.age || 'غير محدد'} سنة</span></div>
                <div class="result-item"><span class="label">💬 الدافع</span><span class="value">${escapeHTML(data.motivation || 'غير متوفر')}</span></div>
                <div class="result-item"><span class="label">📌 الحالة</span><span class="value"><span class="status-badge ${data.status_raw}">${data.status}</span></span></div>
                <div class="result-item"><span class="label">📅 موعد المقابلة</span><span class="value">${escapeHTML(data.interview_date||'لم يحدد')}</span></div>
                <div class="result-item"><span class="label">📝 ملاحظات</span><span class="value">${escapeHTML(data.admin_notes||'لا توجد ملاحظات')}</span></div>
            </div>
            <div class="flex mt-2">
                ${data.id_image ? `<a href="?download=${encodeURIComponent(data.id_image)}" class="btn btn-sm btn-outline"><i class="fas fa-image"></i> البطاقة</a>` : ''}
                ${data.cv_file ? `<a href="?download=${encodeURIComponent(data.cv_file)}" class="btn btn-sm btn-outline"><i class="fas fa-file-pdf"></i> السيرة</a>` : ''}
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
    body.innerHTML += `<div class="msg user">${escapeHTML(msg)}</div>`;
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

function loadPublicAnnouncements(){
 const el=document.getElementById('publicNewsList');if(!el)return;
 const fd=new FormData();fd.append('action','get_public_announcements');
 fetch(location.href,{method:'POST',body:fd}).then(r=>r.json()).then(items=>{
  el.innerHTML=items.length?items.map(n=>`<article class="event-row"><div><strong>${escapeHTML(n.title)}</strong><small>${escapeHTML(n.body||'')}</small><small>${escapeHTML(n.created_at)}</small></div></article>`).join(''):'<p class="text-muted">لا توجد إعلانات عامة حالياً.</p>';
 }).catch(()=>{el.textContent='تعذر تحميل الإعلانات الآن.';});
}
async function servicePost(action,fields={}){const fd=new FormData();fd.append('action',action);Object.entries(fields).forEach(([k,v])=>fd.append(k,v??''));const r=await fetch(location.href,{method:'POST',body:fd});return r.json();}
function loadDigitalServices(){
 servicePost('get_events').then(items=>{const list=document.getElementById('eventsList'),sel=document.getElementById('attendanceEvent');if(!list||!sel)return;list.innerHTML=items.length?items.map(e=>`<div class="event-row"><div><strong>${escapeHTML(e.title)}</strong><small>${escapeHTML(e.governorate||'')} · ${escapeHTML(e.location||'')} · ${escapeHTML(e.starts_at)}</small></div><span class="services-chip">${e.attendee_count} مشارك</span></div>`).join(''):'<p class="text-muted">لا توجد فعاليات بعد.</p>';sel.innerHTML='<option value="">اختر الفعالية</option>'+items.map(e=>`<option value="${e.id}">${escapeHTML(e.title)}</option>`).join('');});
 servicePost('get_trainings').then(items=>{const el=document.getElementById('trainingList');if(el)el.innerHTML=items.length?items.map(t=>`<div class="event-row"><div><strong>${escapeHTML(t.title)}</strong><small>${escapeHTML(t.description||'')}</small></div><span class="services-chip">${t.enrolled_count} مسجل</span></div>`).join(''):'<p class="text-muted">لا توجد مواد تدريبية.</p>';});
 servicePost('get_notifications').then(items=>{const el=document.getElementById('notificationsList');if(el)el.innerHTML=items.length?items.map(n=>`<div class="event-row"><div><strong>${escapeHTML(n.title)}</strong><small>${escapeHTML(n.body||'')}</small></div></div>`).join(''):'<p class="text-muted">لا توجد إعلانات.</p>';});
}
function loadAttendance(){const event_id=document.getElementById('attendanceEvent')?.value||'';servicePost('get_attendance',{event_id}).then(items=>{const el=document.getElementById('attendanceList');if(el)el.innerHTML=items.length?items.map(a=>`<div class="event-row"><div><strong>${escapeHTML(a.full_name)}</strong><small>${escapeHTML(a.status)} · ${escapeHTML(a.checked_in_at||'لم يحضر')}</small></div><span class="services-chip">${a.hours} ساعة</span></div>`).join(''):'<p class="text-muted">لا توجد سجلات حضور.</p>';});}
document.getElementById('eventForm')?.addEventListener('submit',async e=>{e.preventDefault();const r=await servicePost('create_event',Object.fromEntries(new FormData(e.target).entries()));alert(r.success?'تم إنشاء الفعالية':(r.message||'تعذر الحفظ'));if(r.success){e.target.reset();loadDigitalServices();}});
document.getElementById('trainingForm')?.addEventListener('submit',async e=>{e.preventDefault();const r=await servicePost('create_training',Object.fromEntries(new FormData(e.target).entries()));alert(r.success?'تمت إضافة المادة':(r.message||'تعذر الحفظ'));if(r.success){e.target.reset();loadDigitalServices();}});
document.getElementById('notificationForm')?.addEventListener('submit',async e=>{e.preventDefault();const r=await servicePost('create_notification',Object.fromEntries(new FormData(e.target).entries()));alert(r.success?'تم نشر الإعلان':(r.message||'تعذر النشر'));if(r.success){e.target.reset();loadDigitalServices();}});
document.getElementById('attendanceEvent')?.addEventListener('change',loadAttendance);
document.getElementById('checkInBtn')?.addEventListener('click',async()=>{const d=Object.fromEntries(new FormData(document.getElementById('attendanceForm')).entries());const r=await servicePost('check_in',d);const el=document.getElementById('attendanceResult');el.style.display='block';el.textContent=r.message||'تم';loadAttendance();});
document.getElementById('checkOutBtn')?.addEventListener('click',async()=>{const d=Object.fromEntries(new FormData(document.getElementById('attendanceForm')).entries());const r=await servicePost('check_out',d);const el=document.getElementById('attendanceResult');el.style.display='block';el.textContent=r.message||'تم';loadAttendance();});

// ====== إغلاق المودال ======
function closeModal(id) {
    document.getElementById(id || 'detailModal').style.display = 'none';
}
window.onclick = function(e) {
    if (e.target.classList.contains('modal')) e.target.style.display = 'none';
};

// Global request protection: attach the server-issued CSRF token to every POST request.
const mwCsrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
const mwNativeFetch = window.fetch.bind(window);
window.fetch = (resource, options = {}) => {
  const method = String(options.method || 'GET').toUpperCase();
  if (method !== 'POST') return mwNativeFetch(resource, options);
  const headers = new Headers(options.headers || {});
  if (mwCsrfToken) headers.set('X-CSRF-Token', mwCsrfToken);
  return mwNativeFetch(resource, { ...options, headers });
};

// Persistent light/dark appearance preference.
(function initMeshwaryTheme(){
  const root = document.documentElement;
  const button = document.getElementById('themeToggle');
  if (!button) return;
  let saved = 'light';
  try { saved = localStorage.getItem('mesh-theme') || 'light'; } catch (_) {}
  root.dataset.theme = saved === 'dark' ? 'dark' : 'light';
  const paint = () => {
    const dark = root.dataset.theme === 'dark';
    button.innerHTML = dark ? '<i class="fas fa-sun"></i>' : '<i class="fas fa-moon"></i>';
    button.setAttribute('aria-label', dark ? 'تفعيل الوضع الفاتح' : 'تفعيل الوضع الداكن');
    button.title = dark ? 'الوضع الفاتح' : 'الوضع الداكن';
  };
  button.addEventListener('click', () => {
    root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem('mesh-theme', root.dataset.theme); } catch (_) {}
    paint();
  });
  paint();
})();

// ====== التحميل الأولي ======
renderGuide();
<?php if (isLoggedIn()): ?>
loadStats();
loadVolunteers();
loadDigitalServices();
<?php endif; ?>
</script>
</body>
</html>