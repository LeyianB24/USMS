<?php
// ssscs.php - Group 3 - Secondary School Sports Coordination System.
// Members: 
// 17/04781 Tomaka Bezalel -  BIT (PT)
// 21/06010 Tracy Wanjiru - BIT (PT)
// 21/01323 Tabyrita Bukachi - BIT (PT)
// 20/02345 Ann Wanjiku - BIT (PT)
// -------------------- CONFIG --------------------
$db_host = '127.0.0.1';
$db_name = 'ssscs_db';
$db_user = 'root';
$db_pass = ''; 
define('MIN_ACAD_AVERAGE', 40.0);

// -------------------- DB CONNECTION --------------------
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Exception $e) {
    die("DB Connection failed: " . htmlspecialchars($e->getMessage()));
}

// -------------------- SESSIONS --------------------
session_start();

// -------------------- HELPERS --------------------
function is_logged_in() { return isset($_SESSION['user']); }
function current_user() { return $_SESSION['user'] ?? null; }
function require_login() { if (!is_logged_in()) { header('Location: ?action=login'); exit; } }
function flash($msg) { $_SESSION['flash'] = $msg; }
function get_flash() { $m = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $m; }
function check_role($roles) { $u = current_user(); if (!in_array($u['role'], (array)$roles)) { flash("Access denied."); header('Location: ?'); exit; } }

// Fetch helpers
function get_students($pdo) { 
    return $pdo->query("SELECT s.student_id, u.username FROM students s JOIN users u ON s.user_id = u.user_id ORDER BY u.username ASC")->fetchAll(); 
}
function get_sports($pdo) { 
    return $pdo->query("SELECT * FROM sports")->fetchAll(); 
}

// -------------------- POST ACTIONS --------------------
$action = $_REQUEST['action'] ?? 'home';

// ---------- ACTION HANDLER ----------
switch ($action) {
    // REGISTER USER
    case 'register_user':
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $email = trim($_POST['email'] ?? '');
            $role = $_POST['role'] ?? 'student';
            if (!$username || !$password) { flash("Provide username & password."); header('Location: ?action=register'); exit; }

            $stmt = $pdo->prepare("SELECT user_id FROM users WHERE username=?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) { flash("Username exists."); header('Location: ?action=register'); exit; }

            $pw_hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO users (username,password_hash,email,role) VALUES (?,?,?,?)")->execute([$username,$pw_hash,$email,$role]);
            $user_id = $pdo->lastInsertId();
            if ($role==='student') $pdo->prepare("INSERT INTO students (user_id,admission_no,class,house,academic_average) VALUES (?,?,?,?,?)")->execute([$user_id,'ADM'.str_pad($user_id,4,'0',STR_PAD_LEFT),'Form 1','House A',0]);
            flash('Registration successful.'); header('Location: ?action=login'); exit;
        }
        break;

    // LOGIN USER
    case 'login_user':
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $stmt = $pdo->prepare("SELECT * FROM users WHERE username=?");
            $stmt->execute([$username]);
            $user = $stmt->fetch();
            if (!$user || !password_verify($password, $user['password_hash'])) { flash("Invalid credentials."); header('Location: ?action=login'); exit; }
            $_SESSION['user'] = ['user_id'=>$user['user_id'],'username'=>$user['username'],'role'=>$user['role'],'email'=>$user['email']];
            flash("Welcome ".htmlspecialchars($user['username'])); header('Location: ?'); exit;
        }
        break;

    // LOGOUT
    case 'logout': session_destroy(); header('Location: ?action=login'); exit;

    // ADD MARKS (Teacher Only)
    case 'add_marks':
        require_login(); check_role('teacher');
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            $student_id = intval($_POST['student_id'] ?? 0);
            $subject = trim($_POST['subject'] ?? '');
            $score = floatval($_POST['score'] ?? -1);
            $term = trim($_POST['term'] ?? '');
            $year = intval($_POST['year'] ?? date('Y'));
            if (!$student_id || !$subject || $score<0 || !$term) { flash("All fields required."); header('Location: ?'); exit; }

            $pdo->prepare("INSERT INTO academics (student_id,subject,score,term,year) VALUES (?,?,?,?,?)")->execute([$student_id,$subject,$score,$term,$year]);
            $avg = $pdo->prepare("SELECT AVG(score) FROM academics WHERE student_id=?"); $avg->execute([$student_id]); $avg = $avg->fetchColumn();
            $pdo->prepare("UPDATE students SET academic_average=? WHERE student_id=?")->execute([$avg,$student_id]);
            flash("Marks added & average updated."); header('Location: ?'); exit;
        }
        break;

    // REGISTER FOR SPORT (Student Only)
    case 'register_sport':
        require_login(); check_role('student');
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            $u = current_user();
            $sport_id = intval($_POST['sport_id'] ?? 0);
            $srow = $pdo->prepare("SELECT student_id,academic_average FROM students WHERE user_id=?"); 
            $srow->execute([$u['user_id']]); $srow=$srow->fetch();
            if (!$srow||!$sport_id) { flash("Invalid request."); header('Location: ?'); exit; }
            if ($srow['academic_average']<MIN_ACAD_AVERAGE) { flash("Academic eligibility not met."); header('Location: ?'); exit; }
            $term = date('Y'); 
            $stmt = $pdo->prepare("SELECT registration_id FROM registrations WHERE student_id=? AND term=? AND status!='rejected'"); 
            $stmt->execute([$srow['student_id'],$term]);
            if ($stmt->fetch()) { flash("Already registered this term."); header('Location: ?'); exit; }

            $pdo->prepare("INSERT INTO registrations (student_id,sport_id,term,date_registered,status) VALUES (?,?,?,NOW(),'pending')")->execute([$srow['student_id'],$sport_id,$term]);
            flash("Registration submitted."); header('Location: ?'); exit;
        }
        break;

    // APPROVE REGISTRATION (Admin Only)
    case 'approve_registration':
        require_login(); check_role('admin');
        if (isset($_GET['id'])) {
            $reg_id = intval($_GET['id']);
            $pdo->prepare("UPDATE registrations SET status='approved' WHERE registration_id=?")->execute([$reg_id]);
            flash('Student registration approved.');
            header('Location:?'); exit;
        }
        break;

        case 'assign_player':
    require_login(); check_role('admin');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $event_id = intval($_POST['event_id']);
        $student_id = intval($_POST['student_id']);
        $sport_id = intval($_POST['sport_id']);

        // Avoid duplicates
        $ch = $pdo->prepare("SELECT id FROM event_players WHERE event_id=? AND student_id=?");
        $ch->execute([$event_id, $student_id]);
        if ($ch->fetch()) {
            flash("Student already assigned to event.");
            header("Location: ?action=manage_event&event_id=$event_id");
            exit;
        }

        // Add player
        $pdo->prepare("INSERT INTO event_players (event_id, student_id, sport_id) VALUES (?,?,?)")
            ->execute([$event_id, $student_id, $sport_id]);

        // Send notification
        $stu = $pdo->prepare("SELECT user_id FROM students WHERE student_id=?");
        $stu->execute([$student_id]);
        $student = $stu->fetch();

        $msg = "You have been selected to participate in a scheduled event for your registered game.";
        $pdo->prepare("INSERT INTO notifications (title, body, sender_id, target_role) VALUES (?,?,?,?)")
            ->execute(["Event Participation", $msg, $student['user_id'], 'student']);

        flash("Player assigned and notified.");
        header("Location: ?action=manage_event&event_id=$event_id");
        exit;
    }
    break;

    // CREATE EVENT (Admin Only)
case 'create_event':
    require_login(); check_role('admin');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $sport_id = intval($_POST['sport_id']);
        $title = trim($_POST['title']);
        $date = $_POST['date'];
        $start_time = $_POST['start_time'];
        $end_time = $_POST['end_time'];
        $venue_id = intval($_POST['venue_id']);
        $admin_id = current_user()['user_id'];

        // Insert event
        $pdo->prepare("
            INSERT INTO events (sport_id, created_by, title, date, start_time, end_time, venue_id)
            VALUES (?,?,?,?,?,?,?)
        ")->execute([$sport_id, $admin_id, $title, $date, $start_time, $end_time, $venue_id]);

        $event_id = $pdo->lastInsertId();

        // Notify EACH student individually
        $students = $pdo->query("
    SELECT students.student_id, users.user_id 
    FROM students 
    JOIN users ON students.user_id = users.user_id
")->fetchAll();


        $stmt = $pdo->prepare("
            INSERT INTO notifications (title, body, sender_id, receiver_id, target_role)
            VALUES (?,?,?,?,?)
        ");

        foreach ($students as $s) {
            $body = "A new event '$title' is scheduled on $date. Check your events section for details.";
            $stmt->execute([
                'New Event Created',
                $body,
                $admin_id,
                $s['user_id'],
                'student'
            ]);
        }

        flash("Event created and students notified.");
        header('Location: ?');
        exit;
    }
    break;


    case 'manage_event':
    require_login(); check_role('admin');
    $event_id = intval($_GET['event_id'] ?? 0);

    $e = $pdo->prepare("SELECT e.*, s.name AS sport_name FROM events e 
                        JOIN sports s ON e.sport_id = s.sport_id
                        WHERE e.event_id=?");
    $e->execute([$event_id]);
    $event = $e->fetch();

    if (!$event) { echo "Event not found."; exit; }

    $sport_id = $event['sport_id'];

    // Get approved students registered for this sport
    $students = $pdo->prepare("
        SELECT st.student_id, u.username 
        FROM registrations r
        JOIN students st ON r.student_id = st.student_id
        JOIN users u ON st.user_id = u.user_id
        WHERE r.sport_id=? AND r.status='approved'
    ");
    $students->execute([$sport_id]);
    $students = $students->fetchAll();

    // Players already assigned
    $players = $pdo->prepare("
        SELECT ep.id, u.username 
        FROM event_players ep
        JOIN students st ON ep.student_id = st.student_id
        JOIN users u ON st.user_id = u.user_id
        WHERE ep.event_id=?
    ");
    $players->execute([$event_id]);
    $players = $players->fetchAll();

    render_header("Manage Event");

    echo "<h3>Manage Event: ".htmlspecialchars($event['title'])."</h3>
          <p><strong>Sport:</strong> ".htmlspecialchars($event['sport_name'])."</p>
          <p><strong>Date:</strong> {$event['date']} | {$event['start_time']} - {$event['end_time']}</p>
          <hr>";

    echo "<div class='card'><h4>Add Players to This Event</h4>
        <form method='post' action='?action=assign_player'>
            <input type='hidden' name='event_id' value='$event_id'>
            <input type='hidden' name='sport_id' value='$sport_id'>
            <label>Select Student</label>
            <select name='student_id' required><option value=''>-- Select --</option>";

    foreach ($students as $s) {
        echo "<option value='{$s['student_id']}'>".htmlspecialchars($s['username'])."</option>";
    }

    echo "</select>
            <button>Add Player</button>
        </form></div>";

    echo "<div class='card'><h4>Players Assigned</h4>";
    if ($players) {
        echo "<ul>";
        foreach ($players as $p) echo "<li>".htmlspecialchars($p['username'])."</li>";
        echo "</ul>";
    } else echo "<p>No players assigned yet.</p>";
    echo "</div>";

    render_footer();
    exit;
}


// -------------------- RENDERING --------------------
function render_header($title='Secondary School Sports Coordination System') {
    $flash=get_flash();
    echo "<!doctype html><html><head><meta charset='utf-8'><title>".htmlspecialchars($title)."</title><meta name='viewport' content='width=device-width,initial-scale=1'>";
    echo "<style>
        body{font-family:Arial,sans-serif;margin:0;padding:0;background:#f5f7fa;color:#222;}
        .container{max-width:1000px;margin:20px auto;padding:20px;background:#fff;box-shadow:0 2px 6px rgba(0,0,0,0.05);}
        header{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;}
        .flash{background:#fffbdd;padding:10px;border-left:4px solid #ffd33d;margin-bottom:12px;}
        .card{background:#fafafa;padding:12px;border:1px solid #eee;border-radius:6px;margin-bottom:12px;}
        input,select,textarea,button{padding:8px;width:100%;box-sizing:border-box;margin-bottom:8px;}
        button{background:#0366d6;color:#fff;border:none;border-radius:4px;cursor:pointer;}
    </style></head><body><div class='container'>";
    echo "<header><h2>Secondary School Sports Coordination System</h2><div>";
    if (is_logged_in()) {
        $u=current_user();
        echo "Hello, <strong>".htmlspecialchars($u['username'])."</strong> [".htmlspecialchars($u['role'])."] | <a href='?action=logout'>Logout</a>";
    } else echo "<a href='?action=login'>Login</a> | <a href='?action=register'>Register</a>";
    echo "</div></header>";
    if ($flash) echo "<div class='flash'>".htmlspecialchars($flash)."</div>";
}

function render_footer() {
    echo "<footer style='margin-top:20px;font-size:12px;color:#666;'>Secondary School Sports Coordination System &mdash; Group 3</footer></div></body></html>";
}

// -------------------- PAGES --------------------
switch($action) {
    case 'login':
        render_header('Login - SSSCS');
        echo "<h3>Login</h3><form method='post' action='?action=login_user'>
            <label>Username</label><input name='username' required>
            <label>Password</label><input type='password' name='password' required>
            <button>Login</button></form><p><a href='?action=register'>Create account</a></p>";
        render_footer(); exit;

    case 'register':
        render_header('Register - SSSCS');
        echo "<h3>Create account</h3><form method='post' action='?action=register_user'>
            <label>Username</label><input name='username' required>
            <label>Email</label><input type='email' name='email'>
            <label>Password</label><input type='password' name='password' required>
            <label>Role</label><select name='role'>
                <option value='student'>Student</option>
                <option value='teacher'>Teacher</option>
                <option value='admin'>Administrator</option>
            </select>
            <button>Register</button></form>";
        render_footer(); exit;

    case 'home':
    default:
        render_header('Dashboard - SSSCS');
        if (!is_logged_in()) { echo "<p>Welcome! <a href='?action=login'>Login</a> or <a href='?action=register'>Register</a>.</p>"; render_footer(); exit; }

        $u = current_user();

        // Teacher dashboard: add academic marks only
        if ($u['role']==='teacher') {
            $students=get_students($pdo);
            echo "<h3>Add Student Academic Marks</h3><form method='post' action='?action=add_marks' class='card'>
                <label>Student</label><select name='student_id' required><option value=''>-- Select --</option>";
            foreach($students as $s) echo "<option value='{$s['student_id']}'>".htmlspecialchars($s['username'])."</option>";
            echo "</select><label>Subject</label><input type='text' name='subject' required>
                <label>Score</label><input type='number' name='score' min='0' max='100' step='0.01' required>
                <label>Term</label><select name='term'><option>Term 1</option><option>Term 2</option><option>Term 3</option></select>
                <label>Year</label><input type='number' name='year' value='".date('Y')."' required>
                <button>Add Marks</button></form>";
        }

        // Student dashboard: register for sport
        if ($u['role']==='student') {
            $sports=get_sports($pdo);
            echo "<h3>Register for a Sport</h3><form method='post' action='?action=register_sport' class='card'>
                <label>Sport</label><select name='sport_id' required><option value=''>-- Select --</option>";
            foreach($sports as $sp) echo "<option value='{$sp['sport_id']}'>".htmlspecialchars($sp['name'])."</option>";
            echo "</select><button>Register</button></form>";

            // Student Dashboard
if ($u['role'] === 'student') {

    // Fetch student's notifications only
    $notifs = $pdo->prepare("
        SELECT title, body, sent_at 
        FROM notifications 
        WHERE receiver_id = ? 
        ORDER BY sent_at DESC
    ");
    $notifs->execute([$u['user_id']]);
    $notifs = $notifs->fetchAll();

    echo "<h3>Your Notifications</h3><div class='card'>";
    if ($notifs) {
        foreach ($notifs as $n) {
            echo "<p><strong>{$n['title']}</strong><br>"
                .htmlspecialchars($n['body'])
                ."<br><small><em>{$n['sent_at']}</em></small></p><hr>";
        }
    } else {
        echo "<p>No notifications.</p>";
    }
    echo "</div>";

    // Show all events
   // Show all events to student
$events = $pdo->query("
    SELECT e.event_id, e.title, e.date, e.start_time, e.end_time, 
           v.name AS venue_name, s.name AS sport_name
    FROM events e
    JOIN sports s ON e.sport_id = s.sport_id
    JOIN venues v ON e.venue_id = v.venue_id
    ORDER BY e.date DESC
")->fetchAll();

echo "<h3>Upcoming & Previous Events</h3><div class='card'>";
if ($events) {
    echo "<ul>";
    foreach ($events as $ev) {
        echo "<li>
            <strong>".htmlspecialchars($ev['title'])."</strong> | 
            ".htmlspecialchars($ev['sport_name'])." | {$ev['date']} |
            {$ev['start_time']} - {$ev['end_time']} | Venue: 
            ".htmlspecialchars($ev['venue_name'])."</li>";
    }
    echo "</ul>";
} else {
    echo "<p>No events found.</p>";
}
            echo "</div>";
        } // end student dashboard block
    }
       // Admin dashboard
if ($u['role'] === 'admin') {
    echo "<h3>Admin Dashboard</h3>";

    // --- Add New Sport ---
    echo "<div class='card'><h4>Add New Sport</h4>
        <form method='post' action='?action=create_sport'>
            <label>Sport Name</label><input type='text' name='sport_name' required>
            <label>Description</label><input type='text' name='sport_desc'>
            <button>Create Sport</button>
        </form></div>";

    // --- Create New Event ---
    $sports = get_sports($pdo);
    echo "<div class='card'><h4>Create New Event</h4>
        <form method='post' action='?action=create_event'>
            <label>Sport</label><select name='sport_id' required><option value=''>-- Select --</option>";
    foreach ($sports as $sp) echo "<option value='{$sp['sport_id']}'>".htmlspecialchars($sp['name'])."</option>";
    echo "</select>
            <label>Title</label><input type='text' name='title' required>
            <label>Date</label><input type='date' name='date' required>
            <label>Start Time</label><input type='time' name='start_time' required>
            <label>End Time</label><input type='time' name='end_time' required>
            <label>Venue ID</label><input type='number' name='venue_id' required>
            <button>Create Event</button>
        </form></div>";

    // --- Pending Registrations ---
    $pending = $pdo->query("
        SELECT r.registration_id, u.username AS student_name, s.name AS sport_name, r.date_registered
        FROM registrations r
        JOIN students st ON r.student_id = st.student_id
        JOIN users u ON st.user_id = u.user_id
        JOIN sports s ON r.sport_id = s.sport_id
        WHERE r.status='pending'
        ORDER BY r.date_registered ASC
    ")->fetchAll();

    echo "<div class='card'><h4>Pending Student Registrations</h4>";
    if ($pending) {
        echo "<table><tr><th>Student</th><th>Sport</th><th>Date</th><th>Action</th></tr>";
        foreach ($pending as $p) {
            echo "<tr>
                <td>".htmlspecialchars($p['student_name'])."</td>
                <td>".htmlspecialchars($p['sport_name'])."</td>
                <td>{$p['date_registered']}</td>
                <td><a href='?action=approve_registration&id={$p['registration_id']}'>Approve</a></td>
            </tr>";
        }
        echo "</table>";
    } else echo "<p>No pending registrations.</p>";
    echo "</div>";

    // --- Previous Events ---
    $events = $pdo->query("SELECT e.event_id, s.name AS sport_name, e.title, e.date, e.start_time, e.end_time, e.venue_id 
                           FROM events e
                           JOIN sports s ON e.sport_id = s.sport_id
                           ORDER BY e.date DESC")->fetchAll();

    echo "<div class='card'><h4>Previous Events</h4>";
    if ($events) {
        echo "<table><tr><th>Sport</th><th>Title</th><th>Date</th><th>Time</th><th>Venue ID</th><th>Manage</th></tr>";
        foreach ($events as $ev) {
    echo "<tr>
        <td>".htmlspecialchars($ev['sport_name'])."</td>
        <td>".htmlspecialchars($ev['title'])."</td>
        <td>{$ev['date']}</td>
        <td>{$ev['start_time']} - {$ev['end_time']}</td>
        <td>{$ev['venue_id']}</td>
        <td><a href='?action=manage_event&event_id={$ev['event_id']}'>Manage</a></td>
    </tr>";
}
        echo "</table>";
    } else echo "<p>No events found.</p>";
    echo "</div>";
}

        render_footer();
        exit;

} // end pages switch

?>