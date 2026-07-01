<?php
session_start();

// ==========================================
// 1. DATABASE & SETUP
// ==========================================
$dbFile = __DIR__ . '/pocket_money.db';
$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Create Tables
$db->exec("CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT UNIQUE NOT NULL,
    password_hash TEXT NOT NULL,
    role TEXT CHECK(role IN ('parent', 'child')) NOT NULL,
    parent_id INTEGER DEFAULT NULL,
    FOREIGN KEY(parent_id) REFERENCES users(id)
)");

$db->exec("CREATE TABLE IF NOT EXISTS transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    child_id INTEGER NOT NULL,
    admin_id INTEGER DEFAULT NULL,
    amount REAL NOT NULL,
    type TEXT CHECK(type IN ('deposit', 'withdrawal_request', 'withdrawal_approved', 'cash_collected')) NOT NULL,
    description TEXT,
    status TEXT CHECK(status IN ('pending', 'completed')) NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(child_id) REFERENCES users(id),
    FOREIGN KEY(admin_id) REFERENCES users(id)
)");

$db->exec("CREATE TABLE IF NOT EXISTS settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT
)");

// Auto-upgrade schema
try { $db->exec("ALTER TABLE transactions ADD COLUMN admin_id INTEGER"); } catch (Exception $e) {}

// Default setup
$stmt = $db->query("SELECT COUNT(*) FROM users");
if ($stmt->fetchColumn() == 0) {
    $hash = password_hash('admin123', PASSWORD_DEFAULT);
    $db->exec("INSERT INTO users (username, password_hash, role) VALUES ('admin', '$hash', 'parent')");
    $db->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('currency', '£')");
}

// ==========================================
// 2. HELPER FUNCTIONS
// ==========================================
function e($string) { return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8'); }

function getChildBalance($db, $childId) {
    $stmt = $db->prepare("SELECT 
        SUM(CASE WHEN type = 'deposit' AND status = 'completed' THEN amount ELSE 0 END) -
        SUM(CASE WHEN type IN ('withdrawal_approved', 'cash_collected') AND status = 'completed' THEN amount ELSE 0 END) 
        AS balance 
        FROM transactions WHERE child_id = ?");
    $stmt->execute([$childId]);
    return $stmt->fetchColumn() ?: 0.00;
}

function getCurrency($db) {
    $stmt = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'currency'");
    return $stmt->fetchColumn() ?: '£';
}
$currency = getCurrency($db);

// ==========================================
// 3. ROUTING & LOGIC
// ==========================================
$error = ''; $success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'login') {
        $stmt = $db->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$_POST['username']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user && password_verify($_POST['password'], $user['password_hash'])) {
            $_SESSION['user_id'] = $user['id']; $_SESSION['role'] = $user['role']; $_SESSION['username'] = $user['username'];
            header("Location: index.php"); exit;
        } else { $error = "Invalid username or password."; }
    }
    if (isset($_SESSION['user_id'])) {
        $userId = $_SESSION['user_id']; $role = $_SESSION['role'];
        if ($role === 'parent') {
            if ($action === 'add_child') {
                $stmt = $db->prepare("INSERT INTO users (username, password_hash, role, parent_id) VALUES (?, ?, 'child', ?)");
                try { $stmt->execute([$_POST['child_username'], password_hash($_POST['child_password'], PASSWORD_DEFAULT), $userId]); $success = "Child added."; } catch (Exception $e) { $error = "Username exists."; }
            } elseif ($action === 'deposit') {
                $stmt = $db->prepare("INSERT INTO transactions (child_id, admin_id, amount, type, description, status) VALUES (?, ?, ?, 'deposit', ?, 'completed')");
                $stmt->execute([$_POST['child_id'], $userId, abs($_POST['amount']), $_POST['description']]); $success = "Deposited.";
            } elseif ($action === 'penalty') {
                $desc = "Penalty: " . $_POST['category'] . (!empty($_POST['description']) ? " (" . $_POST['description'] . ")" : "");
                $stmt = $db->prepare("INSERT INTO transactions (child_id, admin_id, amount, type, description, status) VALUES (?, ?, ?, 'withdrawal_approved', ?, 'completed')");
                $stmt->execute([$_POST['child_id'], $userId, abs($_POST['amount']), $desc]); $success = "Penalty applied.";
            } elseif ($action === 'approve_withdrawal') {
                $stmt = $db->prepare("UPDATE transactions SET status = 'completed', type = 'withdrawal_approved', admin_id = ? WHERE id = ?");
                $stmt->execute([$userId, $_POST['transaction_id']]); $success = "Approved.";
            } elseif ($action === 'cash_out') {
                $childId = $_POST['child_id']; $amount = getChildBalance($db, $childId);
                if ($amount > 0) {
                    $stmt = $db->prepare("INSERT INTO transactions (child_id, admin_id, amount, type, description, status) VALUES (?, ?, ?, 'cash_collected', 'Cash given in real life', 'completed')");
                    $stmt->execute([$childId, $userId, $amount]); $success = "Cashed out.";
                } else { $error = "No balance."; }
            } elseif ($action === 'update_settings') {
                $stmt = $db->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'currency'");
                $stmt->execute([$_POST['currency']]); $success = "Settings updated.";
            }
        } elseif ($role === 'child') {
            if ($action === 'request_withdrawal') {
                $amount = abs($_POST['amount']); $balance = getChildBalance($db, $userId);
                if ($amount > $balance) { $error = "Insufficient funds."; } else {
                    $stmt = $db->prepare("INSERT INTO transactions (child_id, amount, type, description, status) VALUES (?, ?, 'withdrawal_request', ?, 'pending')");
                    $stmt->execute([$userId, $amount, $_POST['description']]); $success = "Request sent.";
                }
            }
        }
        if ($action === 'logout') { session_destroy(); header("Location: index.php"); exit; }
        if (!$error) { header("Location: index.php?success=" . urlencode($success)); exit; }
    }
}
$success = $_GET['success'] ?? $success;
$isLoggedIn = isset($_SESSION['user_id']); $role = $_SESSION['role'] ?? null; $userId = $_SESSION['user_id'] ?? null;

$totalFamilyBalance = 0; $children = [];
if ($isLoggedIn && $role === 'parent') {
    $stmt = $db->query("SELECT * FROM users WHERE role = 'child'");
    $children = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($children as $c) { $totalFamilyBalance += getChildBalance($db, $c['id']); }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>PocketBank</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#F9F8F6">
    <link href="https://fonts.googleapis.com/css2?family=Lora:ital,wght@0,400;0,500;0,600;1,400&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { serif: ['Lora', 'serif'], sans: ['Inter', 'sans-serif'] },
                    colors: { 
                        cBg: '#F9F8F6', cText: '#2D2B2A', cMuted: '#827F7C', 
                        cAccent: '#D9795C', cDark: '#1E1D1C', cCard: '#F0EFEA' 
                    }
                }
            }
        }
    </script>
    <style>
        body { -webkit-tap-highlight-color: transparent; }
        ::-webkit-scrollbar { display: none; }
        .bottom-sheet { box-shadow: 0 -10px 40px rgba(0,0,0,0.03); }
    </style>
</head>
<body class="bg-cBg text-cText font-sans antialiased min-h-screen flex flex-col pt-safe pb-20">

    <header class="px-6 py-4 flex justify-between items-center z-10 relative">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-full bg-cCard border border-stone-200 flex items-center justify-center shadow-sm overflow-hidden">
                <span class="text-lg"><?= $isLoggedIn ? '👤' : '🏦' ?></span>
            </div>
        </div>
        <h1 class="text-xl font-serif font-medium tracking-wide text-cText"><?= $isLoggedIn ? 'PocketBank' : 'Welcome' ?></h1>
        <?php if ($isLoggedIn): ?>
            <form method="POST" class="m-0">
                <input type="hidden" name="action" value="logout">
                <button type="submit" class="text-sm font-medium text-cMuted hover:text-cText transition">Log out</button>
            </form>
        <?php else: ?>
            <div class="w-10"></div>
        <?php endif; ?>
    </header>

    <div class="flex-grow w-full max-w-lg mx-auto relative z-10 flex flex-col">
        
        <div class="px-6 relative z-20">
            <?php if ($error): ?>
                <div class="bg-[#FFF8F6] text-cAccent font-medium p-4 rounded-xl mb-4 text-sm border border-[#F3E6E2]"><?= e($error) ?></div>
            <?php endif; ?>
            <?php if ($success): ?>
                <div class="bg-[#F4FAEE] text-[#4A7231] font-medium p-4 rounded-xl mb-4 text-sm border border-[#E3EFE0]"><?= e($success) ?></div>
            <?php endif; ?>
        </div>

        <?php if (!$isLoggedIn): ?>
            <div class="px-6 mt-12">
                <h2 class="text-4xl font-serif text-cText mb-2 text-center">Sign in</h2>
                <p class="text-cMuted text-center mb-10">Manage family finances gracefully.</p>
                <form method="POST" class="bg-white p-8 rounded-3xl shadow-sm border border-stone-100">
                    <input type="hidden" name="action" value="login">
                    <div class="mb-5">
                        <label class="block text-sm font-medium text-cMuted mb-2">Username</label>
                        <input type="text" name="username" required class="w-full px-4 py-3 bg-cBg border-none rounded-xl focus:ring-2 focus:ring-cAccent outline-none transition text-cText">
                    </div>
                    <div class="mb-8">
                        <label class="block text-sm font-medium text-cMuted mb-2">Password</label>
                        <input type="password" name="password" required class="w-full px-4 py-3 bg-cBg border-none rounded-xl focus:ring-2 focus:ring-cAccent outline-none transition text-cText">
                    </div>
                    <button type="submit" class="w-full bg-cDark text-white font-serif text-lg py-4 rounded-xl hover:bg-black transition active:scale-[0.98]">Continue</button>
                </form>
            </div>

        <?php elseif ($role === 'parent'): ?>
            <div class="text-center pt-2 pb-8 relative z-10">
                <h2 class="text-5xl font-serif text-cText mb-2">-<?= $currency ?><?= number_format($totalFamilyBalance, 2) ?></h2>
                <p class="text-sm font-medium text-cMuted">Total distributed to children</p>
            </div>

            <div class="relative h-24 mx-6 mb-[-2rem] z-0 flex justify-center">
                <div class="absolute top-0 w-64 h-32 bg-cAccent rounded-t-2xl shadow-sm opacity-90 border-t border-white/20" style="background-image: repeating-linear-gradient(45deg, transparent, transparent 10px, rgba(0,0,0,0.05) 10px, rgba(0,0,0,0.05) 20px);"></div>
                <div class="absolute top-4 w-72 h-32 bg-cDark rounded-t-2xl shadow-md border-t border-white/10 flex items-start p-4">
                    <span class="font-serif text-white/50 text-xl font-bold italic tracking-tighter">pocketbank</span>
                </div>
            </div>

            <div class="flex-grow bg-white rounded-t-[2rem] bottom-sheet pt-6 px-6 z-20 relative border-t border-stone-100 pb-12">
                
                <div class="flex gap-2 mb-8 overflow-x-auto pb-2 scrollbar-hide">
                    <button onclick="toggleSection('deposit')" class="flex-shrink-0 bg-cBg border border-stone-200 px-5 py-2.5 rounded-full text-sm font-medium text-cText active:scale-95 transition">Send Money</button>
                    <button onclick="toggleSection('penalty')" class="flex-shrink-0 bg-cBg border border-stone-200 px-5 py-2.5 rounded-full text-sm font-medium text-cText active:scale-95 transition">Deduct</button>
                    <button onclick="toggleSection('manage')" class="flex-shrink-0 bg-cBg border border-stone-200 px-5 py-2.5 rounded-full text-sm font-medium text-cText active:scale-95 transition">Manage</button>
                </div>

                <div id="action-forms" class="mb-8">
                    <form id="form-deposit" method="POST" class="hidden bg-cBg p-5 rounded-2xl border border-stone-200 mb-6">
                        <h3 class="font-serif text-lg mb-3">Deposit Funds</h3>
                        <input type="hidden" name="action" value="deposit">
                        <select name="child_id" required class="w-full bg-white mb-3 px-4 py-3 border border-stone-200 rounded-xl outline-none font-medium text-cText">
                            <option value="">Select Child...</option>
                            <?php foreach ($children as $c) echo '<option value="'.$c['id'].'">'.e($c['username']).'</option>'; ?>
                        </select>
                        <div class="flex gap-3 mb-3">
                            <input type="number" step="0.01" name="amount" placeholder="<?= $currency ?>0.00" required class="w-1/3 bg-white px-4 py-3 border border-stone-200 rounded-xl outline-none font-medium">
                            <input type="text" name="description" placeholder="Reference" required class="w-2/3 bg-white px-4 py-3 border border-stone-200 rounded-xl outline-none font-medium">
                        </div>
                        <button type="submit" class="w-full bg-cDark text-white font-serif py-3 rounded-xl hover:bg-black transition">Send</button>
                    </form>

                    <div id="form-manage" class="hidden bg-cBg p-5 rounded-2xl border border-stone-200 mb-6">
                        <h3 class="font-serif text-lg mb-4">Settings & Accounts</h3>
                        <form method="POST" class="mb-4 flex gap-2">
                            <input type="hidden" name="action" value="update_settings">
                            <input type="text" name="currency" value="<?= e($currency) ?>" class="w-16 bg-white px-4 py-2 border border-stone-200 rounded-xl text-center outline-none">
                            <button class="flex-1 bg-white border border-stone-200 rounded-xl text-sm font-medium">Save Currency</button>
                        </form>
                        <form method="POST" class="flex gap-2">
                            <input type="hidden" name="action" value="add_child">
                            <input type="text" name="child_username" placeholder="Child Name" required class="flex-1 bg-white px-3 py-2 border border-stone-200 rounded-xl text-sm outline-none">
                            <input type="password" name="child_password" placeholder="Pass" required class="w-24 bg-white px-3 py-2 border border-stone-200 rounded-xl text-sm outline-none">
                            <button class="bg-cDark text-white px-4 rounded-xl text-sm font-medium">Add</button>
                        </form>
                    </div>
                </div>

                <?php
                $stmt = $db->query("SELECT t.*, c.username as child_name FROM transactions t JOIN users c ON t.child_id = c.id WHERE t.status = 'pending'");
                $requests = $stmt->fetchAll();
                if (!empty($requests)): ?>
                    <h4 class="text-xs font-bold text-cMuted uppercase tracking-widest mb-3">Action Required</h4>
                    <div class="space-y-4 mb-8">
                        <?php foreach ($requests as $req): ?>
                            <div class="flex items-center justify-between group">
                                <div class="flex items-center gap-4">
                                    <div class="w-10 h-10 rounded-xl bg-orange-50 text-cAccent flex items-center justify-center font-bold text-lg border border-orange-100">?</div>
                                    <div>
                                        <p class="font-medium text-cText leading-tight"><?= e($req['child_name']) ?> request</p>
                                        <p class="text-xs text-cMuted mt-0.5"><?= e($req['description']) ?></p>
                                    </div>
                                </div>
                                <div class="flex items-center gap-3">
                                    <span class="font-medium"><?= $currency ?><?= number_format($req['amount'], 2) ?></span>
                                    <form method="POST">
                                        <input type="hidden" name="action" value="approve_withdrawal">
                                        <input type="hidden" name="transaction_id" value="<?= $req['id'] ?>">
                                        <button class="bg-cAccent text-white text-xs font-bold px-3 py-1.5 rounded-lg">Approve</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h4 class="text-xs font-bold text-cMuted uppercase tracking-widest mb-4">Accounts</h4>
                <div class="space-y-6">
                    <?php if (empty($children)): ?><p class="text-sm text-cMuted">No accounts added.</p><?php endif; ?>
                    <?php foreach ($children as $child): $balance = getChildBalance($db, $child['id']); ?>
                        <div>
                            <div class="flex justify-between items-center mb-2">
                                <div class="flex items-center gap-4">
                                    <div class="w-10 h-10 rounded-xl bg-cBg flex items-center justify-center text-lg border border-stone-200 shadow-sm">
                                        <?= strtoupper(substr($child['username'], 0, 1)) ?>
                                    </div>
                                    <div>
                                        <p class="font-medium text-cText leading-tight"><?= e($child['username']) ?></p>
                                        <p class="text-xs text-cMuted mt-0.5">Child Account</p>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <p class="font-serif font-medium text-lg text-cText"><?= $currency ?><?= number_format($balance, 2) ?></p>
                                </div>
                            </div>
                            <form method="POST" class="ml-14">
                                <input type="hidden" name="action" value="cash_out">
                                <input type="hidden" name="child_id" value="<?= $child['id'] ?>">
                                <button class="text-[11px] font-medium text-cAccent hover:underline tracking-wide">Empty to Cash</button>
                            </form>
                            <div class="ml-14 mt-3 h-[1px] bg-stone-100"></div>
                        </div>
                    <?php endforeach; ?>
                </div>

            </div>

            <script>
                function toggleSection(id) {
                    const forms = document.getElementById('action-forms').children;
                    for (let form of forms) {
                        if (form.id === 'form-' + id) {
                            form.classList.toggle('hidden');
                        } else {
                            form.classList.add('hidden');
                        }
                    }
                }
            </script>

        <?php elseif ($role === 'child'): ?>
            <?php
            $balance = getChildBalance($db, $userId);
            $stmt = $db->prepare("SELECT t.*, a.username as admin_name FROM transactions t LEFT JOIN users a ON t.admin_id = a.id WHERE t.child_id = ? ORDER BY t.created_at DESC LIMIT 30");
            $stmt->execute([$userId]);
            $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
            ?>

            <div class="text-center pt-2 pb-8 relative z-10">
                <h2 class="text-5xl font-serif text-cText mb-2"><?= $currency ?><?= number_format($balance, 2) ?></h2>
                <p class="text-sm font-medium text-cMuted">Available to use</p>
            </div>

            <div class="relative h-24 mx-6 mb-[-2rem] z-0 flex justify-center">
                <div class="absolute top-0 w-64 h-32 bg-cAccent rounded-t-2xl shadow-sm opacity-90 border-t border-white/20" style="background-image: repeating-linear-gradient(45deg, transparent, transparent 10px, rgba(0,0,0,0.05) 10px, rgba(0,0,0,0.05) 20px);"></div>
                <div class="absolute top-4 w-72 h-32 bg-cDark rounded-t-2xl shadow-md border-t border-white/10 p-4">
                    <span class="font-serif text-white/50 text-xl font-bold italic tracking-tighter block text-right">pocketbank</span>
                </div>
            </div>

            <div class="flex-grow bg-white rounded-t-[2rem] bottom-sheet pt-6 px-6 z-20 relative border-t border-stone-100 pb-12">
                
                <div class="flex bg-cBg rounded-xl p-1 mb-6 border border-stone-100">
                    <button class="flex-1 py-1.5 bg-white rounded-lg shadow-sm text-sm font-medium text-cText">Feed</button>
                    <button class="flex-1 py-1.5 text-sm font-medium text-cMuted">Manage</button>
                </div>

                <form method="POST" class="bg-cBg p-4 rounded-2xl border border-stone-100 mb-8 flex gap-3">
                    <input type="hidden" name="action" value="request_withdrawal">
                    <input type="number" step="0.01" name="amount" placeholder="<?= $currency ?>0.00" max="<?= $balance ?>" required class="w-1/3 bg-white px-3 py-2 border border-stone-200 rounded-xl outline-none font-medium text-sm">
                    <input type="text" name="description" placeholder="Ask parent for cash..." required class="flex-1 bg-white px-3 py-2 border border-stone-200 rounded-xl outline-none font-medium text-sm">
                    <button type="submit" class="bg-cText text-white px-4 rounded-xl text-sm font-medium hover:bg-black transition">Ask</button>
                </form>

                <div class="space-y-1">
                    <?php 
                    if(empty($history)) echo '<p class="text-sm text-cMuted text-center mt-8">No activity yet.</p>';
                    
                    $currentDate = '';
                    foreach ($history as $txn): 
                        // Date Grouping logic
                        $txnDate = date('l, j M', strtotime($txn['created_at']));
                        if ($txnDate !== $currentDate) {
                            echo "<h4 class='text-[10px] font-bold text-cMuted uppercase tracking-widest mt-6 mb-4'>{$txnDate}</h4>";
                            $currentDate = $txnDate;
                        }

                        $isDeposit = ($txn['type'] === 'deposit');
                        $isPending = ($txn['status'] === 'pending');
                        $isPenalty = (strpos($txn['description'], 'Penalty:') === 0);
                        
                        $title = e($txn['description']);
                        $subtitle = 'Parent Transaction';
                        $iconStr = $isDeposit ? '+' : '-';
                        $iconBg = 'bg-cBg border-stone-200';
                        $amountColor = $isDeposit ? 'text-[#4A7231]' : 'text-cText';
                        $rightSub = '';

                        if ($isPenalty) {
                            $title = 'Penalty';
                            $subtitle = str_replace('Penalty: ', '', e($txn['description']));
                            $iconBg = 'bg-[#FFF8F6] border-[#F3E6E2] text-cAccent';
                            $iconStr = '!';
                        } elseif ($txn['type'] === 'withdrawal_request') {
                            $title = 'Request';
                            $subtitle = e($txn['description']);
                            $rightSub = 'Pending';
                            $amountColor = 'text-cMuted';
                        } elseif ($txn['type'] === 'withdrawal_approved' || $txn['type'] === 'cash_collected') {
                            $subtitle = 'Approved ' . ($txn['admin_name'] ? e($txn['admin_name']) : '');
                            if ($txn['type'] === 'cash_collected') $title = 'Cash Out';
                        }
                    ?>
                        <div class="flex items-start justify-between py-3 group">
                            <div class="flex gap-4">
                                <div class="w-10 h-10 rounded-xl <?= $iconBg ?> border flex items-center justify-center font-serif text-lg font-bold text-cText/70 shadow-sm mt-0.5">
                                    <?= $iconStr ?>
                                </div>
                                <div>
                                    <p class="font-medium text-cText leading-tight"><?= $title ?></p>
                                    <div class="flex items-center gap-2 mt-1">
                                        <?php if($isDeposit): ?>
                                            <div class="h-1 w-12 bg-[#4A7231] rounded-full"></div>
                                        <?php elseif($isPenalty): ?>
                                            <div class="h-1 w-12 bg-cAccent rounded-full"></div>
                                        <?php else: ?>
                                            <div class="h-1 w-12 bg-stone-300 rounded-full"></div>
                                        <?php endif; ?>
                                        <p class="text-[11px] text-cMuted"><?= $subtitle ?></p>
                                    </div>
                                </div>
                            </div>
                            <div class="text-right">
                                <p class="font-serif font-medium text-lg <?= $amountColor ?>">
                                    <?= $isPending ? '' : ($isDeposit ? '+' : '') ?><?= $currency ?><?= number_format($txn['amount'], 2) ?>
                                </p>
                                <?php if ($rightSub): ?>
                                    <p class="text-[10px] text-cAccent font-medium mt-0.5"><?= $rightSub ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

        <?php endif; ?>
    </div>

    <?php if ($isLoggedIn): ?>
    <div class="fixed bottom-0 left-0 w-full bg-white border-t border-stone-100 px-6 py-2 pb-safe z-50">
        <div class="max-w-lg mx-auto flex justify-between items-center pt-2 pb-1">
            <button class="flex flex-col items-center gap-1 w-16">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="text-cAccent"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>
                <span class="text-[10px] font-medium text-cAccent">Home</span>
            </button>
            <button class="flex flex-col items-center gap-1 w-16 opacity-40">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"></path></svg>
                <span class="text-[10px] font-medium">Notes</span>
            </button>
            <button class="flex flex-col items-center gap-1 w-16 opacity-40">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                <span class="text-[10px] font-medium">Help</span>
            </button>
        </div>
    </div>
    <style> .pb-safe { padding-bottom: env(safe-area-inset-bottom, 20px); } </style>
    <?php endif; ?>

    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => { navigator.serviceWorker.register('sw.js').catch(() => {}); });
        }
    </script>
</body>
</html>