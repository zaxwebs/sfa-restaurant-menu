<?php
// Single-file Restaurant Menu + Admin (PHP 8+, SQLite, Bootstrap 5)
// Quickstart: drop this file on a PHP server, visit /?admin=1&page=dashboard, login admin/changeme, then change the password in Admin → Settings.

declare(strict_types=1);
session_set_cookie_params([
	'lifetime' => 0,
	'path' => '/',
	'domain' => '',
	'secure' => isset($_SERVER['HTTPS']),
	'httponly' => true,
	'samesite' => 'Lax'
]);
session_start();

// ---------- minimal hard settings ----------
const APP_TITLE = 'Menu';
const UPLOAD_DIR = 'uploads';
const MAX_UPLOAD_BYTES = 3_000_000; // ~3 MB
const ADMIN_USER = 'admin'; // username is fixed
const DEFAULT_ITEM_IMG = 'images/default-item.webp'; // <- default fallback image (public/admin)

// ---------- headers / tiny CSP ----------
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

// ---------- db boot ----------
$db = new PDO('sqlite:menu.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL;");
$db->exec(
	"CREATE TABLE IF NOT EXISTS settings(
     key TEXT PRIMARY KEY,
     val TEXT NOT NULL
   );
   CREATE TABLE IF NOT EXISTS categories(
     id INTEGER PRIMARY KEY,
     name TEXT UNIQUE NOT NULL
   );
   CREATE TABLE IF NOT EXISTS items(
     id INTEGER PRIMARY KEY,
     name TEXT NOT NULL,
     price REAL NOT NULL DEFAULT 0,
     veg INTEGER NOT NULL DEFAULT 1,
     category_id INTEGER,
     descr TEXT,
     img TEXT,
     FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE SET NULL
   );"
);

// seed default admin hash if missing
$hash = $db->query("SELECT val FROM settings WHERE key='admin_hash'")->fetchColumn();
if ($hash === false) {
	$db->prepare("INSERT INTO settings(key,val) VALUES('admin_hash',?)")
		->execute([password_hash('changeme', PASSWORD_DEFAULT)]);
	$hash = $db->query("SELECT val FROM settings WHERE key='admin_hash'")->fetchColumn();
}
if (!is_dir(UPLOAD_DIR))
	@mkdir(UPLOAD_DIR, 0775, true);

// ---------- helpers ----------
function g($k, $d = '')
{
	return $_GET[$k] ?? $d;
}
function p($k, $d = '')
{
	return $_POST[$k] ?? $d;
}
function h($s)
{
	return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
function csrf()
{
	if (empty($_SESSION['csrf']))
		$_SESSION['csrf'] = bin2hex(random_bytes(16));
	return $_SESSION['csrf'];
}
function check_csrf()
{
	if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['csrf'] ?? '') !== ($_SESSION['csrf'] ?? '')))
		die('Bad CSRF');
}
function is_admin()
{
	return !empty($_SESSION['admin']);
}
function flash($m, $type = 'info')
{
	$_SESSION['flash'][] = ['m' => $m, 't' => $type];
}
function flashed()
{
	if (!empty($_SESSION['flash'])) {
		foreach ($_SESSION['flash'] as $f) {
			echo '<div class="alert alert-' . $f['t'] . ' py-2 my-2">' . h($f['m']) . '</div>';
		}
		unset($_SESSION['flash']);
	}
}
function setting_get(PDO $db, string $key, ?string $default = null): ?string
{
	$v = $db->prepare("SELECT val FROM settings WHERE key=?");
	$v->execute([$key]);
	$r = $v->fetchColumn();
	return ($r === false) ? $default : $r;
}
function setting_set(PDO $db, string $key, string $val): void
{
	$db->prepare("INSERT INTO settings(key,val) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET val=excluded.val")->execute([$key, $val]);
}

// --- admin nav helpers ---
function admin_page(): string
{
	return (string) ($_GET['page'] ?? 'dashboard');
}
function admin_url(string $page, array $q = []): string
{
	$q = array_merge(['admin' => 1, 'page' => $page], $q);
	return '?' . http_build_query($q);
}
function admin_active(string $page): string
{
	return admin_page() === $page ? 'active' : '';
}

// ---------- auth / rate limit ----------
if (!isset($_SESSION['login_tries']))
	$_SESSION['login_tries'] = 0;
if (!isset($_SESSION['login_block_until']))
	$_SESSION['login_block_until'] = 0;

if (p('action') === 'login') {
	check_csrf();
	$now = time();
	if ($now < (int) $_SESSION['login_block_until']) {
		flash('Too many attempts. Try again in a minute.', 'danger');
	} else {
		$u = trim((string) p('u', ''));
		$pw = (string) p('p', '');
		$hash = setting_get($db, 'admin_hash', '');
		if ($u === ADMIN_USER && $hash && password_verify($pw, $hash)) {
			$_SESSION['admin'] = 1;
			$_SESSION['login_tries'] = 0;
			flash('Logged in.', 'success');
			header('Location: ?admin=1&page=dashboard');
			exit;
		} else {
			$_SESSION['login_tries'] = ((int) $_SESSION['login_tries']) + 1;
			if ($_SESSION['login_tries'] >= 5) {
				$_SESSION['login_block_until'] = time() + 60;
				$_SESSION['login_tries'] = 0;
			}
			flash('Bad credentials', 'danger');
		}
	}
}
if (g('logout')) {
	session_destroy();
	header('Location: ?');
	exit;
}

// ---------- admin actions ----------
if (is_admin() && $_SERVER['REQUEST_METHOD'] === 'POST') {
	check_csrf();
	$a = p('action');

	if ($a === 'save_cat') {
		$id = (int) p('id', 0);
		$name = trim((string) p('name', ''));
		if ($name === '') {
			flash('Name required', 'warning');
		} else if ($id) {
			$st = $db->prepare('UPDATE categories SET name=? WHERE id=?');
			$st->execute([$name, $id]);
			flash('Category updated', 'success');
		} else {
			$st = $db->prepare('INSERT OR IGNORE INTO categories(name) VALUES(?)');
			$st->execute([$name]);
			flash('Category saved', 'success');
		}
		header('Location: ?admin=1&page=categories');
		exit;
	}

	if ($a === 'del_cat') {
		$id = (int) p('id');
		$db->prepare('DELETE FROM categories WHERE id=?')->execute([$id]);
		flash('Category deleted', 'success');
		header('Location: ?admin=1&page=categories');
		exit;
	}

	if ($a === 'save_item') {
		$id = (int) p('id', 0);
		$name = trim((string) p('name', ''));
		$price = (float) p('price', 0);
		$veg = (int) p('veg', 1);
		$cat = p('category_id') !== '' ? (int) p('category_id') : null;
		$descr = trim((string) p('descr', ''));
		$originPage = p('origin', 'items'); // items | item_add | item_edit

		if ($name === '') {
			flash('Item name required', 'warning');
			// return user to where they were
			if ($id > 0) {
				header('Location: ' . admin_url('item_edit', ['id' => $id]));
			} else {
				header('Location: ' . admin_url('item_add'));
			}
			exit;
		}

		$imgPath = p('img_existing', '');
		// handle upload if present
		if (!empty($_FILES['img']['name']) && is_uploaded_file($_FILES['img']['tmp_name'])) {
			if (filesize($_FILES['img']['tmp_name']) > MAX_UPLOAD_BYTES) {
				flash('Image too large (max ~3MB).', 'danger');
				header('Location: ' . ($id ? admin_url('item_edit', ['id' => $id]) : admin_url('item_add')));
				exit;
			}
			$fi = new finfo(FILEINFO_MIME_TYPE);
			$mime = $fi->file($_FILES['img']['tmp_name']) ?: '';
			$allowed = [
				'image/jpeg' => 'jpg',
				'image/png' => 'png',
				'image/gif' => 'gif',
				'image/webp' => 'webp'
			];
			if (!isset($allowed[$mime])) {
				flash('Invalid image', 'danger');
				header('Location: ' . ($id ? admin_url('item_edit', ['id' => $id]) : admin_url('item_add')));
				exit;
			}
			$ext = $allowed[$mime];
			$fname = UPLOAD_DIR . '/' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
			if (!move_uploaded_file($_FILES['img']['tmp_name'], $fname)) {
				flash('Upload failed', 'danger');
				header('Location: ' . ($id ? admin_url('item_edit', ['id' => $id]) : admin_url('item_add')));
				exit;
			}
			// if replacing, delete old one
			if ($imgPath && $imgPath !== $fname && preg_match('~^' . preg_quote(UPLOAD_DIR, '~') . '/~', $imgPath) && file_exists($imgPath)) {
				@unlink($imgPath);
			}
			$imgPath = $fname;
			@chmod($imgPath, 0644);
		}

		if ($id) {
			$st = $db->prepare('UPDATE items SET name=?,price=?,veg=?,category_id=?,descr=?,img=? WHERE id=?');
			$st->execute([$name, $price, $veg, $cat, $descr, $imgPath ?: null, $id]);
			flash('Item updated', 'success');
			header('Location: ' . admin_url('item_edit', ['id' => $id]));
			exit;
		} else {
			$st = $db->prepare('INSERT INTO items(name,price,veg,category_id,descr,img) VALUES(?,?,?,?,?,?)');
			$st->execute([$name, $price, $veg, $cat, $descr, $imgPath ?: null]);
			$newId = (int) $db->lastInsertId();
			flash('Item added', 'success');
			// After adding, go to edit page for further tweaks
			header('Location: ' . admin_url('item_edit', ['id' => $newId]));
			exit;
		}
	}

	if ($a === 'del_item') {
		$id = (int) p('id');
		$row = $db->prepare('SELECT img FROM items WHERE id=?');
		$row->execute([$id]);
		$r = $row->fetch(PDO::FETCH_ASSOC);
		if ($r && !empty($r['img']) && preg_match('~^' . preg_quote(UPLOAD_DIR, '~') . '/~', $r['img']) && file_exists($r['img']))
			@unlink($r['img']);
		$db->prepare('DELETE FROM items WHERE id=?')->execute([$id]);
		flash('Item deleted', 'success');
		header('Location: ?admin=1&page=items');
		exit;
	}

	if ($a === 'change_pw') {
		$cur = (string) p('cur', '');
		$n1 = (string) p('n1', '');
		$n2 = (string) p('n2', '');
		$hash = setting_get($db, 'admin_hash', '');
		if (!$hash || !password_verify($cur, $hash)) {
			flash('Current password incorrect', 'danger');
		} else if (strlen($n1) < 6) {
			flash('New password must be at least 6 chars', 'warning');
		} else if ($n1 !== $n2) {
			flash('Passwords do not match', 'warning');
		} else {
			setting_set($db, 'admin_hash', password_hash($n1, PASSWORD_DEFAULT));
			flash('Password updated', 'success');
		}
		header('Location: ?admin=1&page=settings');
		exit;
	}

	if ($a === 'export_json') {
		// forced download of JSON export
		$cats = $db->query('SELECT id,name FROM categories ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
		$items = $db->query('SELECT id,name,price,veg,category_id,descr,img FROM items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$payload = json_encode(['categories' => $cats, 'items' => $items], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="menu-export-' . date('Ymd_His') . '.json"');
		echo $payload;
		exit;
	}

	if ($a === 'import_json') {
		$json = '';
		if (!empty($_FILES['import']['name']) && is_uploaded_file($_FILES['import']['tmp_name'])) {
			$json = file_get_contents($_FILES['import']['tmp_name']);
		} else {
			$json = (string) p('import_text', '');
		}
		$data = json_decode($json, true);
		if (!$data || !is_array($data)) {
			flash('Invalid JSON', 'danger');
			header('Location: ?admin=1&page=settings');
			exit;
		}
		$db->beginTransaction();
		try {
			if (isset($data['categories']) && is_array($data['categories'])) {
				foreach ($data['categories'] as $c) {
					if (!empty($c['name'])) {
						$db->prepare('INSERT OR IGNORE INTO categories(name) VALUES(?)')->execute([$c['name']]);
					}
				}
			}
			if (isset($data['items']) && is_array($data['items'])) {
				foreach ($data['items'] as $it) {
					$name = trim((string) ($it['name'] ?? ''));
					if ($name === '')
						continue;
					$price = (float) ($it['price'] ?? 0);
					$veg = (int) ($it['veg'] ?? 1);
					$descr = (string) ($it['descr'] ?? '');
					$img = null;
					$cid = null;
					if (isset($it['category_id']) && $it['category_id']) {
						$cid = (int) $it['category_id'];
					} elseif (isset($it['category']) && $it['category'] !== '') {
						$st = $db->prepare('SELECT id FROM categories WHERE name=?');
						$st->execute([$it['category']]);
						$cid = (int) ($st->fetchColumn() ?: 0) ?: null;
					}
					$db->prepare('INSERT INTO items(name,price,veg,category_id,descr,img) VALUES(?,?,?,?,?,?)')
						->execute([$name, $price, $veg, $cid, $descr, $img]);
				}
			}
			$db->commit();
			flash('Import complete', 'success');
		} catch (Throwable $e) {
			$db->rollBack();
			flash('Import failed: ' . $e->getMessage(), 'danger');
		}
		header('Location: ?admin=1&page=settings');
		exit;
	}
}

// ---------- data helpers ----------
$tmp = $db->query('SELECT id,name FROM categories ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$cats = [];
foreach ($tmp as $r) {
	$cats[(int) $r['id']] = $r['name'];
}

// Load edit item if on edit page
$editItem = null;
if (is_admin() && admin_page() === 'item_edit' && g('id')) {
	$st = $db->prepare('SELECT * FROM items WHERE id=?');
	$st->execute([(int) g('id')]);
	$editItem = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---------- query (public) ----------
$q = trim((string) g('q', ''));
$veg = g('veg', '');
$cid = (int) g('cat', 0);
$where = [];
$params = [];
if ($q !== '') {
	$where[] = '(i.name LIKE :q OR i.descr LIKE :q)';
	$params[':q'] = '%' . $q . '%';
}
if ($veg !== '') {
	$where[] = 'i.veg=:veg';
	$params[':veg'] = (int) $veg;
}
if ($cid) {
	$where[] = 'i.category_id=:cid';
	$params[':cid'] = $cid;
}
$sql = 'SELECT i.*,c.name c_name FROM items i LEFT JOIN categories c ON c.id=i.category_id';
if ($where)
	$sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY COALESCE(c.name,\'Uncategorized\'), i.name';
$st = $db->prepare($sql);
$st->execute($params);
$items = $st->fetchAll(PDO::FETCH_ASSOC);

// helper: is default password?
$usingDefault = password_verify('changeme', (string) setting_get($db, 'admin_hash', ''));

// ---------- admin stats (for dashboard) ----------
$stats = [
	'items' => (int) $db->query('SELECT COUNT(*) FROM items')->fetchColumn(),
	'cats' => (int) $db->query('SELECT COUNT(*) FROM categories')->fetchColumn(),
	'veg' => (int) $db->query('SELECT COUNT(*) FROM items WHERE veg=1')->fetchColumn(),
	'non' => (int) $db->query('SELECT COUNT(*) FROM items WHERE veg=0')->fetchColumn(),
	'uploads_bytes' => 0
];
if (is_dir(UPLOAD_DIR)) {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(UPLOAD_DIR, FilesystemIterator::SKIP_DOTS)) as $f) {
		if ($f->isFile())
			$stats['uploads_bytes'] += $f->getSize();
	}
}

// ---------- view ----------
?><!doctype html>
<html lang="en">

<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?= h(APP_TITLE) ?></title>
	<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
	<style>
		body {
			background: #fafafa
		}

		.container {
			max-width: 980px
		}

		.card img {
			object-fit: cover;
			height: 160px
		}

		.badge-veg {
			background: #198754
		}

		.badge-non {
			background: #dc3545
		}

		.list-group .active {
			background: #0d6efd;
			border-color: #0d6efd;
		}

		footer {
			font-size: .875rem;
			color: #666
		}
	</style>
</head>

<body>
	<nav class="navbar navbar-expand-lg bg-body-tertiary mb-3">
		<div class="container">
			<a class="navbar-brand" href="?">🍽️ <?= h(APP_TITLE) ?></a>
			<div class="ms-auto">
				<?php if (is_admin()): ?>
					<a class="btn btn-sm btn-outline-secondary" href="?admin=1&page=dashboard">Admin</a>
					<a class="btn btn-sm btn-outline-danger" href="?logout=1">Logout</a>
				<?php else: ?>
					<a class="btn btn-sm btn-primary" href="?admin=1&page=dashboard">Admin</a>
				<?php endif; ?>
			</div>
		</div>
	</nav>

	<div class="container">
		<?php flashed(); ?>

		<?php if (g('admin') && !is_admin()): ?>
			<div class="row">
				<div class="col-md-6">
					<div class="card">
						<div class="card-body">
							<h5 class="card-title mb-3">Admin Login</h5>
							<form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input
									type="hidden" name="action" value="login">
								<div class="mb-2"><label class="form-label">User</label><input name="u" class="form-control"
										required value="admin"></div>
								<div class="mb-2"><label class="form-label">Password</label><input type="password" name="p"
										class="form-control" required></div>
								<button class="btn btn-primary">Login</button>
								<div class="form-text mt-2">Default: admin / changeme</div>
							</form>
						</div>
					</div>
				</div>
			</div>

		<?php elseif (g('admin') && is_admin()): ?>
			<?php if ($usingDefault): ?>
				<div class="alert alert-warning">You are using the default password. Please change it in <a
						href="<?= h(admin_url('settings')) ?>" class="alert-link">Settings</a>.</div>
			<?php endif; ?>

			<div class="row g-3">
				<!-- Sidebar -->
				<div class="col-md-3">
					<div class="list-group">
						<a class="list-group-item list-group-item-action <?= admin_active('dashboard') ?>"
							href="<?= h(admin_url('dashboard')) ?>">🏠 Dashboard</a>
						<a class="list-group-item list-group-item-action <?= admin_active('items') ?>"
							href="<?= h(admin_url('items')) ?>">🍜 Items</a>
						<a class="list-group-item list-group-item-action <?= admin_active('item_add') ?>"
							href="<?= h(admin_url('item_add')) ?>">➕ Add Item</a>
						<a class="list-group-item list-group-item-action <?= admin_active('categories') ?>"
							href="<?= h(admin_url('categories')) ?>">🗂️ Categories</a>
						<a class="list-group-item list-group-item-action <?= admin_active('settings') ?>"
							href="<?= h(admin_url('settings')) ?>">⚙️ Settings</a>
					</div>
					<div class="mt-3 d-grid gap-2">
						<a class="btn btn-sm btn-outline-secondary" href="?">View site</a>
						<a class="btn btn-sm btn-outline-danger" href="?logout=1">Logout</a>
					</div>
				</div>

				<!-- Page content -->
				<div class="col-md-9">
					<?php switch (admin_page()):
						case 'dashboard': ?>
							<div class="card">
								<div class="card-body">
									<h5 class="card-title mb-3">Dashboard</h5>
									<div class="row text-center">
										<div class="col-6 col-lg-3 mb-3">
											<div class="p-3 border rounded bg-light">
												<div class="small text-muted">Items</div>
												<div class="fs-4 fw-bold"><?= $stats['items'] ?></div>
											</div>
										</div>
										<div class="col-6 col-lg-3 mb-3">
											<div class="p-3 border rounded bg-light">
												<div class="small text-muted">Categories</div>
												<div class="fs-4 fw-bold"><?= $stats['cats'] ?></div>
											</div>
										</div>
										<div class="col-6 col-lg-3 mb-3">
											<div class="p-3 border rounded bg-light">
												<div class="small text-muted">Veg</div>
												<div class="fs-4 fw-bold"><?= $stats['veg'] ?></div>
											</div>
										</div>
										<div class="col-6 col-lg-3 mb-3">
											<div class="p-3 border rounded bg-light">
												<div class="small text-muted">Non-Veg</div>
												<div class="fs-4 fw-bold"><?= $stats['non'] ?></div>
											</div>
										</div>
									</div>
									<div class="mt-3 small text-muted">
										Uploads dir size: <?= number_format($stats['uploads_bytes'] / 1024, 1) ?> KB
									</div>
								</div>
							</div>
							<?php break;

						case 'categories': ?>
							<div class="row g-3">
								<div class="col-lg-6">
									<div class="card">
										<div class="card-body">
											<h5 class="card-title">Add / Edit Category</h5>
											<form method="post" class="row g-2 align-items-end">
												<input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden"
													name="action" value="save_cat">
												<input type="hidden" name="id" value="<?= h(g('edit_cat', '')) ?>">
												<div class="col-8"><label class="form-label">Name</label><input name="name"
														class="form-control"
														value="<?= h(isset($_GET['edit_cat']) && isset($cats[(int) $_GET['edit_cat']]) ? $cats[(int) $_GET['edit_cat']] : '') ?>"
														required></div>
												<div class="col-4 d-grid"><button class="btn btn-primary">Save</button></div>
											</form>
										</div>
									</div>
								</div>
								<div class="col-lg-6">
									<div class="card">
										<div class="card-body">
											<h5 class="card-title">Categories</h5>
											<div class="list-group">
												<?php foreach ($cats as $id => $name): ?>
													<div class="list-group-item d-flex justify-content-between align-items-center">
														<div><?= h($name) ?></div>
														<div class="d-flex gap-1">
															<a class="btn btn-sm btn-outline-secondary"
																href="<?= h(admin_url('categories', ['edit_cat' => $id])) ?>">Edit</a>
															<form method="post" onsubmit="return confirm('Delete category?');">
																<input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
																<input type="hidden" name="action" value="del_cat"><input type="hidden"
																	name="id" value="<?= $id ?>">
																<button class="btn btn-sm btn-outline-danger">Del</button>
															</form>
														</div>
													</div>
												<?php endforeach;
												if (!$cats): ?>
													<div class="text-muted p-2">No categories yet.</div><?php endif; ?>
											</div>
										</div>
									</div>
								</div>
							</div>
							<?php break;

						case 'items': ?>
							<?php
							// admin list filters + pagination
							$as = trim((string) g('s', ''));
							$acid = (int) g('cat', 0);
							$pageNo = max(1, (int) g('p', 1));
							$per = 10;
							$awhere = [];
							$apar = [];
							if ($as !== '') {
								$awhere[] = '(i.name LIKE :s OR i.descr LIKE :s)';
								$apar[':s'] = "%$as%";
							}
							if ($acid) {
								$awhere[] = 'i.category_id=:cid';
								$apar[':cid'] = $acid;
							}
							$sqlCnt = 'SELECT COUNT(*) FROM items i';
							if ($awhere)
								$sqlCnt .= ' WHERE ' . implode(' AND ', $awhere);
							$stcnt = $db->prepare($sqlCnt);
							$stcnt->execute($apar);
							$total = (int) $stcnt->fetchColumn();
							$pages = max(1, (int) ceil($total / $per));
							$off = ($pageNo - 1) * $per;

							$sqlList = 'SELECT i.*,COALESCE(c.name,\'Uncategorized\') c_name FROM items i LEFT JOIN categories c ON c.id=i.category_id';
							if ($awhere)
								$sqlList .= ' WHERE ' . implode(' AND ', $awhere);
							$sqlList .= ' ORDER BY c_name,i.name LIMIT :per OFFSET :off';
							$stlist = $db->prepare($sqlList);
							foreach ($apar as $k => $v)
								$stlist->bindValue($k, $v);
							$stlist->bindValue(':per', $per, PDO::PARAM_INT);
							$stlist->bindValue(':off', $off, PDO::PARAM_INT);
							$stlist->execute();
							$admItems = $stlist->fetchAll(PDO::FETCH_ASSOC);
							?>

							<div class="d-flex justify-content-between align-items-center mb-2">
								<h5 class="mb-0">Items</h5>
								<a class="btn btn-sm btn-primary" href="<?= h(admin_url('item_add')) ?>">➕ Add Item</a>
							</div>

							<div class="card mb-3">
								<div class="card-body">
									<form class="row g-2 align-items-end" method="get">
										<input type="hidden" name="admin" value="1"><input type="hidden" name="page" value="items">
										<div class="col-md-6"><label class="form-label">Search</label><input name="s"
												value="<?= h($as) ?>" class="form-control" placeholder="Name or description"></div>
										<div class="col-md-4"><label class="form-label">Category</label>
											<select name="cat" class="form-select">
												<option value="0">All</option>
												<?php foreach ($cats as $id => $name):
													$sel = ($acid === $id) ? 'selected' : '';
													echo "<option value='{$id}' {$sel}>" . h($name) . "</option>";
												endforeach; ?>
											</select>
										</div>
										<div class="col-md-2 d-grid"><label class="form-label">&nbsp;</label><button
												class="btn btn-primary">Filter</button></div>
									</form>
								</div>
							</div>

							<div class="card">
								<div class="card-body">
									<div class="d-flex justify-content-between align-items-center mb-2">
										<h6 class="mb-0">All Items (<?= $total ?>)</h6>
										<?php if ($pages > 1): ?>
											<nav>
												<ul class="pagination pagination-sm mb-0">
													<?php for ($i = 1; $i <= $pages; $i++):
														$u = admin_url('items', ['s' => $as, 'cat' => $acid, 'p' => $i]); ?>
														<li class="page-item <?= $i === $pageNo ? 'active' : '' ?>"><a class="page-link"
																href="<?= h($u) ?>"><?= $i ?></a></li>
													<?php endfor; ?>
												</ul>
											</nav>
										<?php endif; ?>
									</div>
									<div class="table-responsive">
										<table class="table table-sm align-middle">
											<thead>
												<tr>
													<th>Item</th>
													<th>Cat</th>
													<th>$</th>
													<th>Type</th>
													<th>Img</th>
													<th style="width:200px"></th>
												</tr>
											</thead>
											<tbody>
												<?php foreach ($admItems as $it): ?>
													<tr>
														<td><?= h($it['name']) ?></td>
														<td><?= h($it['c_name']) ?></td>
														<td><?= number_format((float) $it['price'], 2) ?></td>
														<td><?php if ($it['veg'])
															echo '<span class="badge badge-veg">Veg</span>';
														else
															echo '<span class="badge badge-non">Non-Veg</span>'; ?>
														</td>
														<td>
															<?php
															$imgOk = !empty($it['img']) && preg_match('~^' . preg_quote(UPLOAD_DIR, '~') . '/~', $it['img']) && file_exists($it['img']);
															$thumb = $imgOk ? $it['img'] : DEFAULT_ITEM_IMG;
															?>
															<a href="<?= h($imgOk ? $it['img'] : DEFAULT_ITEM_IMG) ?>"
																target="_blank">view</a>
														</td>
														<td class="text-end">
															<a class="btn btn-sm btn-outline-secondary"
																href="<?= h(admin_url('item_edit', ['id' => $it['id']])) ?>">Edit</a>
															<form method="post" class="d-inline"
																onsubmit="return confirm('Delete item?');">
																<input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
																<input type="hidden" name="action" value="del_item"><input type="hidden"
																	name="id" value="<?= $it['id'] ?>">
																<button class="btn btn-sm btn-outline-danger">Del</button>
															</form>
														</td>
													</tr>
												<?php endforeach;
												if (!$admItems): ?>
													<tr>
														<td colspan="6" class="text-muted">No items to show.</td>
													</tr><?php endif; ?>
											</tbody>
										</table>
									</div>
								</div>
							</div>
							<?php break;

						case 'item_add': ?>
							<div class="card mb-3">
								<div class="card-body">
									<h5 class="card-title">Add Item</h5>
									<form method="post" enctype="multipart/form-data">
										<input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action"
											value="save_item">
										<input type="hidden" name="origin" value="item_add">
										<input type="hidden" name="id" value="">
										<input type="hidden" name="img_existing" value="">
										<div class="row g-2">
											<div class="col-md-6"><label class="form-label">Name</label><input name="name"
													class="form-control" required></div>
											<div class="col-md-3"><label class="form-label">Price</label><input type="number"
													step="0.01" name="price" class="form-control" required></div>
											<div class="col-md-3"><label class="form-label">Type</label>
												<select name="veg" class="form-select">
													<option value="1">Veg</option>
													<option value="0">Non-Veg</option>
												</select>
											</div>
											<div class="col-md-6"><label class="form-label">Category</label>
												<select name="category_id" class="form-select">
													<option value="">— None —</option>
													<?php foreach ($cats as $id => $name):
														echo "<option value='{$id}'>" . h($name) . "</option>";
													endforeach; ?>
												</select>
											</div>
											<div class="col-md-6"><label class="form-label">Image</label>
												<input type="file" name="img" accept="image/*" class="form-control">
												<div class="form-text">Optional. Default image will be used if empty.</div>
											</div>
											<div class="col-12"><label class="form-label">Description</label><textarea name="descr"
													class="form-control" rows="2"></textarea></div>
											<div class="col-md-4 d-grid"><button class="btn btn-primary">Save</button></div>
											<div class="col-md-8 d-flex align-items-center"><small class="text-muted">JPG/PNG/WebP
													(max ~3MB).</small></div>
										</div>
									</form>
								</div>
							</div>
							<?php break;

						case 'item_edit': ?>
							<?php if (!$editItem): ?>
								<div class="alert alert-danger">Item not found.</div>
							<?php else: ?>
								<div class="card mb-3">
									<div class="card-body">
										<div class="d-flex justify-content-between align-items-center">
											<h5 class="card-title mb-0">Edit Item: <?= h($editItem['name']) ?></h5>
											<a class="btn btn-sm btn-outline-secondary" href="<?= h(admin_url('items')) ?>">Back to
												Items</a>
										</div>
										<form method="post" enctype="multipart/form-data" class="mt-3">
											<input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action"
												value="save_item">
											<input type="hidden" name="origin" value="item_edit">
											<input type="hidden" name="id" value="<?= h($editItem['id']) ?>">
											<input type="hidden" name="img_existing" value="<?= h($editItem['img'] ?? '') ?>">
											<div class="row g-2">
												<div class="col-md-6"><label class="form-label">Name</label><input name="name"
														class="form-control" value="<?= h($editItem['name']) ?>" required></div>
												<div class="col-md-3"><label class="form-label">Price</label><input type="number"
														step="0.01" name="price" class="form-control"
														value="<?= h($editItem['price']) ?>" required></div>
												<div class="col-md-3"><label class="form-label">Type</label>
													<select name="veg" class="form-select">
														<option value="1" <?= $editItem['veg'] ? 'selected' : '' ?>>Veg</option>
														<option value="0" <?= $editItem['veg'] ? '' : 'selected' ?>>Non-Veg</option>
													</select>
												</div>
												<div class="col-md-6"><label class="form-label">Category</label>
													<select name="category_id" class="form-select">
														<option value="">— None —</option>
														<?php foreach ($cats as $id => $name):
															$sel = (isset($editItem['category_id']) && (int) $editItem['category_id'] === $id) ? 'selected' : '';
															echo "<option value='{$id}' {$sel}>" . h($name) . "</option>";
														endforeach; ?>
													</select>
												</div>
												<div class="col-md-6"><label class="form-label">Image</label>
													<input type="file" name="img" accept="image/*" class="form-control">
													<?php
													$imgOk = !empty($editItem['img']) && preg_match('~^' . preg_quote(UPLOAD_DIR, '~') . '/~', $editItem['img']) && file_exists($editItem['img']);
													$curImg = $imgOk ? $editItem['img'] : DEFAULT_ITEM_IMG;
													?>
													<div class="form-text">Current: <a href="<?= h($curImg) ?>"
															target="_blank"><?= h(basename($curImg)) ?></a></div>
												</div>
												<div class="col-12"><label class="form-label">Description</label><textarea name="descr"
														class="form-control" rows="3"><?= h($editItem['descr'] ?? '') ?></textarea>
												</div>
												<div class="col-md-4 d-grid"><button class="btn btn-primary">Save changes</button></div>
												<div class="col-md-8 d-flex align-items-center"><small class="text-muted">Leave image
														empty to keep current (or default).</small></div>
											</div>
										</form>
										<hr>
										<form method="post" onsubmit="return confirm('Delete this item permanently?');">
											<input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
											<input type="hidden" name="action" value="del_item"><input type="hidden" name="id"
												value="<?= $editItem['id'] ?>">
											<button class="btn btn-outline-danger btn-sm">Delete Item</button>
										</form>
									</div>
								</div>
							<?php endif; ?>
							<?php break;

						case 'settings':
						default: ?>
							<div class="card">
								<div class="card-body">
									<h5 class="card-title">Settings &amp; Tools</h5>
									<div class="row g-3">
										<div class="col-md-6">
											<h6>Change Password</h6>
											<form method="post" class="row g-2">
												<input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden"
													name="action" value="change_pw">
												<div class="col-12"><label class="form-label">Current</label><input type="password"
														name="cur" class="form-control" required></div>
												<div class="col-12"><label class="form-label">New</label><input type="password"
														name="n1" class="form-control" required></div>
												<div class="col-12"><label class="form-label">Repeat</label><input type="password"
														name="n2" class="form-control" required></div>
												<div class="col-12 d-grid"><button class="btn btn-primary">Update</button></div>
											</form>
										</div>
										<div class="col-md-6">
											<h6>Export / Import</h6>
											<form method="post" class="mb-2">
												<input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden"
													name="action" value="export_json">
												<button class="btn btn-outline-secondary">Download JSON Export</button>
											</form>
											<form method="post" enctype="multipart/form-data" class="row g-2">
												<input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden"
													name="action" value="import_json">
												<div class="col-12"><input type="file" name="import" accept="application/json"
														class="form-control"></div>
												<div class="col-12"><textarea name="import_text" class="form-control" rows="3"
														placeholder='Or paste JSON here...'></textarea></div>
												<div class="col-12 d-grid"><button class="btn btn-outline-primary"
														onclick="return confirm('Importing will add new categories/items. Continue?')">Import</button>
												</div>
											</form>
										</div>
									</div>
								</div>
							</div>
							<?php break;
					endswitch; ?>
				</div>
			</div>

		<?php else: ?>
			<div class="card mb-3">
				<div class="card-body">
					<form class="row g-2 align-items-end" method="get">
						<div class="col-md-5"><label class="form-label">Search</label><input name="q" value="<?= h($q) ?>"
								placeholder="Find dishes..." class="form-control"></div>
						<div class="col-md-3"><label class="form-label">Category</label>
							<select name="cat" class="form-select">
								<option value="0">All</option>
								<?php foreach ($cats as $id => $name):
									$sel = ($cid === $id) ? 'selected' : '';
									echo "<option value='{$id}' {$sel}>" . h($name) . "</option>";
								endforeach; ?>
							</select>
						</div>
						<div class="col-md-2"><label class="form-label">Type</label>
							<select name="veg" class="form-select">
								<option value="" <?= ($veg === '' ? 'selected' : '') ?>>All</option>
								<option value="1" <?= ($veg === '1' ? 'selected' : '') ?>>Veg</option>
								<option value="0" <?= ($veg === '0' ? 'selected' : '') ?>>Non-Veg</option>
							</select>
						</div>
						<div class="col-md-2 d-grid"><label class="form-label">&nbsp;</label><button
								class="btn btn-primary">Filter</button></div>
					</form>
				</div>
			</div>

			<?php if ($items):
				$group = null;
				foreach ($items as $it):
					$grp = $it['c_name'] ?? 'Uncategorized';
					if ($group !== $grp) {
						$group = $grp;
						echo '<h5 class="mt-3 mb-2">' . h($group) . '</h5>';
					} ?>
					<div class="card mb-2">
						<div class="row g-0 align-items-stretch">
							<div class="col-md-3">
								<?php
								$imgOk = !empty($it['img']) && preg_match('~^' . preg_quote(UPLOAD_DIR, '~') . '/~', $it['img']) && file_exists($it['img']);
								$imgSrc = $imgOk ? $it['img'] : DEFAULT_ITEM_IMG;
								?>
								<img src="<?= h($imgSrc) ?>" class="w-100" alt="">
							</div>
							<div class="col-md-9">
								<div class="card-body">
									<div class="d-flex justify-content-between flex-wrap">
										<h5 class="card-title mb-1"><?= h($it['name']) ?></h5>
										<div class="ms-2 fw-semibold">$<?= number_format((float) $it['price'], 2) ?></div>
									</div>
									<p class="card-text small mb-2 text-muted"><?= nl2br(h($it['descr'])) ?></p>
									<?php if ($it['veg']): ?><span class="badge badge-veg">Veg</span><?php else: ?><span
											class="badge badge-non">Non-Veg</span><?php endif; ?>
								</div>
							</div>
						</div>
					</div>
				<?php endforeach; else: ?>
				<div class="text-muted">No items found. Try adjusting filters.</div>
			<?php endif; ?>
		<?php endif; ?>

		<footer class="mt-4 mb-5 text-center">
			Simple demo · <a href="?admin=1&page=dashboard">Admin</a> · SQLite file: menu.db
		</footer>
	</div>

	<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>

</html>