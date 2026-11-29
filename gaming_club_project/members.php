<?php
// members.php - member features.
//
//   members.php                    list + live search               
//   members.php?action=add         add form (also creates the login account)
//   members.php?action=edit&id=5   edit form
//   POST action=save               create / update a member
//   POST action=delete             delete a member and their account

require 'auth.php';
require 'db.php';
require_admin();

$platforms = ['PC', 'PlayStation', 'Xbox', 'Nintendo Switch', 'Mobile'];

$view   = 'list';          
$errors = [];
$editId = 0;
$member = [
    'real_name' => '', 'gamertag' => '', 'email' => '', 'program' => '',
    'favorite_game' => '', 'gaming_platform' => '',
    'username' => '', 'role' => 'member',
];

// post
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $postAction = $_POST['action'] ?? '';

    //SAVE
    if ($postAction === 'save') {
        $editId = (int)($_POST['member_id'] ?? 0);
        $isEdit = $editId > 0;

        $data = [];
        foreach (['real_name', 'gamertag', 'email', 'program', 'favorite_game', 'gaming_platform'] as $f) {
            $data[$f] = trim($_POST[$f] ?? '');
        }

        //Validation
        if ($data['real_name'] === '' || strlen($data['real_name']) > 100) {
            $errors[] = 'Please enter a real name (up to 100 characters).';
        }
        if ($data['gamertag'] === '' || strlen($data['gamertag']) > 50) {
            $errors[] = 'Please enter a gamertag (up to 50 characters).';
        }
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL) || strlen($data['email']) > 100) {
            $errors[] = 'Please enter a valid email address.';
        }
        if ($data['gaming_platform'] !== '' && !in_array($data['gaming_platform'], $platforms, true)) {
            $errors[] = 'Please choose a platform from the list.';
        }

        $username = '';
        $password = '';
        $role     = 'member';
        if (!$isEdit) {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $role     = ($_POST['role'] ?? 'member') === 'admin' ? 'admin' : 'member';

            if (!preg_match('/^[A-Za-z0-9_]{3,50}$/', $username)) {
                $errors[] = 'Username must be 3-50 characters: letters, numbers and underscores only.';
            }
            if (strlen($password) < 8) {
                $errors[] = 'Password must be at least 8 characters.';
            }
        }

       
        if (!$errors) {
            $stmt = $pdo->prepare('SELECT gamertag, email FROM members WHERE (gamertag = ? OR email = ?) AND member_id <> ?');
            $stmt->execute([$data['gamertag'], $data['email'], $editId]);
            foreach ($stmt->fetchAll() as $row) {
                if (strcasecmp($row['gamertag'], $data['gamertag']) === 0) {
                    $errors[] = 'That gamertag is already in use.';
                }
                if (strcasecmp($row['email'], $data['email']) === 0) {
                    $errors[] = 'That email is already registered.';
                }
            }

            if (!$isEdit) {
                $stmt = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
                $stmt->execute([$username]);
                if ($stmt->fetchColumn()) {
                    $errors[] = 'That username is already taken.';
                }
            }
        }

        // Save
        if (!$errors) {
            try {
                if ($isEdit) {
                    $stmt = $pdo->prepare('SELECT member_id FROM members WHERE member_id = ?');
                    $stmt->execute([$editId]);
                    if (!$stmt->fetchColumn()) {
                        flash('danger', 'Member not found.');
                        header('Location: members.php');
                        exit;
                    }

                    $stmt = $pdo->prepare(
                        'UPDATE members
                         SET real_name = ?, gamertag = ?, email = ?, program = ?, favorite_game = ?, gaming_platform = ?
                         WHERE member_id = ?'
                    );
                    $stmt->execute([
                        $data['real_name'], $data['gamertag'], $data['email'],
                        $data['program'], $data['favorite_game'], $data['gaming_platform'],
                        $editId,
                    ]);
                    flash('success', 'Member updated.');
                } else {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)');
                    $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role]);
                    $userId = (int)$pdo->lastInsertId();

                    $stmt = $pdo->prepare(
                        'INSERT INTO members (user_id, real_name, gamertag, email, program, favorite_game, gaming_platform, join_date)
                         VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE())'
                    );
                    $stmt->execute([
                        $userId, $data['real_name'], $data['gamertag'], $data['email'],
                        $data['program'], $data['favorite_game'], $data['gaming_platform'],
                    ]);

                    $pdo->commit();
                    flash('success', 'Member added.');
                }
                header('Location: members.php');
                exit;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Member save failed: ' . $e->getMessage());
                $errors[] = 'Could not save the member. Please try again.';
            }
        }

       
        $view   = 'form';
        $member = array_merge($member, $data, ['username' => $username, 'role' => $role]);
    }

    //DELETE
    elseif ($postAction === 'delete') {
        $id = (int)($_POST['member_id'] ?? 0);

        $stmt = $pdo->prepare('SELECT member_id, user_id, real_name FROM members WHERE member_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            flash('danger', 'Member not found.');
        } elseif ((int)$row['user_id'] === (int)$_SESSION['user_id']) {
           
            flash('danger', 'You cannot delete your own account.');
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM registrations WHERE member_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM members WHERE member_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$row['user_id']]);
                $pdo->commit();
                flash('success', 'Deleted ' . $row['real_name'] . '.');
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Member delete failed: ' . $e->getMessage());
                flash('danger', 'Could not delete the member. Please try again.');
            }
        }
        header('Location: members.php');
        exit;
    }

    else {
        header('Location: members.php');
        exit;
    }
}

//get
elseif (in_array($_GET['action'] ?? '', ['add', 'edit'], true)) {
    $view = 'form';

    if ($_GET['action'] === 'edit') {
        $editId = (int)($_GET['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM members WHERE member_id = ?');
        $stmt->execute([$editId]);
        $row = $stmt->fetch();

        if (!$row) {
            flash('danger', 'Member not found.');
            header('Location: members.php');
            exit;
        }
        foreach (['real_name', 'gamertag', 'email', 'program', 'favorite_game', 'gaming_platform'] as $f) {
            $member[$f] = (string)($row[$f] ?? '');
        }
    }
}

// list view
$flash = null;
if ($view === 'list') {
    $q = trim($_GET['q'] ?? '');
    $like = '%' . $q . '%';

    $stmt = $pdo->prepare(
        'SELECT member_id, real_name, gamertag, email, program, favorite_game, gaming_platform
         FROM members
         WHERE real_name LIKE ? OR gamertag LIKE ? OR email LIKE ?
            OR program LIKE ? OR favorite_game LIKE ?
         ORDER BY real_name'
    );
    $stmt->execute([$like, $like, $like, $like, $like]);
    $members = $stmt->fetchAll();

    $flash = get_flash();
}

function val(array $a, string $k): string
{
    return htmlspecialchars((string)($a[$k] ?? ''));
}

$pageTitle = $view === 'form' ? ($editId > 0 ? 'Edit Member' : 'Add Member') : 'Members';
require 'header.php';
?>

<?php if ($view === 'form'): ?>
<div class="row justify-content-center">
    <div class="col-12 col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header">
                <h1 class="h5 mb-0"><?= htmlspecialchars($pageTitle) ?></h1>
            </div>
            <div class="card-body">

                <?php if ($errors): ?>
                    <div class="alert alert-danger" role="alert">
                        <ul class="mb-0">
                            <?php foreach ($errors as $err): ?>
                                <li><?= htmlspecialchars($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="post" action="members.php" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save">
                    <?php if ($editId > 0): ?>
                        <input type="hidden" name="member_id" value="<?= $editId ?>">
                    <?php endif; ?>

                    <?php if ($editId === 0): ?>
                    <h2 class="h6 text-muted mb-3">Login Account</h2>
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <label for="username" class="form-label">Username</label>
                            <input type="text" class="form-control" id="username" name="username"
                                   value="<?= val($member, 'username') ?>" pattern="[A-Za-z0-9_]{3,50}" required>
                            <div class="invalid-feedback">3-50 characters: letters, numbers, underscores.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="password" class="form-label">Temporary Password</label>
                            <input type="password" class="form-control" id="password" name="password"
                                   minlength="8" required>
                            <div class="invalid-feedback">At least 8 characters.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="role" class="form-label">Role</label>
                            <select class="form-select" id="role" name="role">
                                <option value="member" <?= $member['role'] === 'member' ? 'selected' : '' ?>>Member</option>
                                <option value="admin"  <?= $member['role'] === 'admin'  ? 'selected' : '' ?>>Admin</option>
                            </select>
                        </div>
                    </div>
                    <h2 class="h6 text-muted mb-3">Member Profile</h2>
                    <?php endif; ?>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="real_name" class="form-label">Real Name</label>
                            <input type="text" class="form-control" id="real_name" name="real_name"
                                   value="<?= val($member, 'real_name') ?>" maxlength="100" required>
                            <div class="invalid-feedback">Please enter a name.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="gamertag" class="form-label">Gamertag</label>
                            <input type="text" class="form-control" id="gamertag" name="gamertag"
                                   value="<?= val($member, 'gamertag') ?>" maxlength="50" required>
                            <div class="invalid-feedback">Please enter a gamertag.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="email" class="form-label">Email</label>
                            <input type="email" class="form-control" id="email" name="email"
                                   value="<?= val($member, 'email') ?>" maxlength="100" required>
                            <div class="invalid-feedback">Please enter a valid email.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="program" class="form-label">Program</label>
                            <input type="text" class="form-control" id="program" name="program"
                                   value="<?= val($member, 'program') ?>" maxlength="100">
                        </div>

                        <div class="col-md-6">
                            <label for="favorite_game" class="form-label">Favourite Game</label>
                            <input type="text" class="form-control" id="favorite_game" name="favorite_game"
                                   value="<?= val($member, 'favorite_game') ?>" maxlength="100">
                        </div>

                        <div class="col-md-6">
                            <label for="gaming_platform" class="form-label">Gaming Platform</label>
                            <select class="form-select" id="gaming_platform" name="gaming_platform">
                                <option value="">Choose...</option>
                                <?php foreach ($platforms as $p): ?>
                                    <option value="<?= htmlspecialchars($p) ?>"
                                        <?= ($member['gaming_platform'] ?? '') === $p ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($p) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mt-4 d-flex gap-2">
                        <button type="submit" class="btn btn-primary">Save</button>
                        <a href="members.php" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>

(function () {
    const form = document.querySelector('.needs-validation');
    form.addEventListener('submit', function (e) {
        if (!form.checkValidity()) {
            e.preventDefault();
            e.stopPropagation();
        }
        form.classList.add('was-validated');
    });
})();
</script>

<?php else: ?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-3 gap-2">
    <h1 class="h3 mb-0">Members</h1>
    <a href="members.php?action=add" class="btn btn-success">
        <i class="bi bi-plus-lg"></i> Add Member
    </a>
</div>

<?php if ($flash): ?>
    <div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($flash['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- search -->
<form class="row g-2 mb-3" method="get" action="members.php" id="searchForm">
    <div class="col-12 col-md-6 col-lg-4">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" id="searchBox" name="q" class="form-control"
                   placeholder="Search by name, gamertag, game..."
                   value="<?= htmlspecialchars($q) ?>" autocomplete="off">
        </div>
    </div>
</form>

<div class="card shadow-sm">
    <div class="table-responsive">
        <table class="table table-striped table-hover mb-0 align-middle">
            <thead class="table-dark">
                <tr>
                    <th>Name</th>
                    <th>Gamertag</th>
                    <th>Email</th>
                    <th>Program</th>
                    <th>Favourite Game</th>
                    <th>Platform</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody id="memberTableBody">
                <?php if (!$members): ?>
                    <tr><td colspan="7" class="text-center text-muted py-3">No members found.</td></tr>
                <?php endif; ?>

                <?php foreach ($members as $m): ?>
                <tr>
                    <td><?= htmlspecialchars($m['real_name']) ?></td>
                    <td><?= htmlspecialchars($m['gamertag']) ?></td>
                    <td><?= htmlspecialchars($m['email']) ?></td>
                    <td><?= htmlspecialchars($m['program'] ?? '') ?></td>
                    <td><?= htmlspecialchars($m['favorite_game'] ?? '') ?></td>
                    <td><span class="badge text-bg-secondary"><?= htmlspecialchars($m['gaming_platform'] ?? '') ?></span></td>
                    <td class="text-end table-actions">
                        <a href="members.php?action=edit&id=<?= (int)$m['member_id'] ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                        <button type="button" class="btn btn-sm btn-outline-danger"
                                data-bs-toggle="modal" data-bs-target="#deleteModal"
                                data-id="<?= (int)$m['member_id'] ?>"
                                data-name="<?= htmlspecialchars($m['real_name']) ?>">Delete</button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>


<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post" action="members.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="deleteModalLabel">Delete member?</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    Are you sure you want to delete <strong id="deleteName"></strong>?
                    Their login account and event registrations will be deleted too. This cannot be undone.
                    <input type="hidden" name="member_id" id="deleteId">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Delete</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>

document.getElementById('deleteModal').addEventListener('show.bs.modal', function (event) {
    const btn = event.relatedTarget;
    document.getElementById('deleteId').value = btn.getAttribute('data-id');
    document.getElementById('deleteName').textContent = btn.getAttribute('data-name');
});

//search
const searchBox = document.getElementById('searchBox');
const tbody = document.getElementById('memberTableBody');
let timer = null;


document.getElementById('searchForm').addEventListener('submit', function (e) {
    e.preventDefault();
    runSearch();
});

searchBox.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(runSearch, 250);  
});

function runSearch() {
    fetch('search_members.php?q=' + encodeURIComponent(searchBox.value.trim()))
        .then(function (res) {
            if (!res.ok) { throw new Error('Search failed'); }
            return res.json();
        })
        .then(renderRows)
        .catch(function () {
            tbody.innerHTML = '';
            tbody.appendChild(messageRow('Search failed. Please try again.'));
        });
}

function messageRow(text) {
    const tr = document.createElement('tr');
    const td = document.createElement('td');
    td.colSpan = 7;
    td.className = 'text-center text-muted py-3';
    td.textContent = text;
    tr.appendChild(td);
    return tr;
}

function cell(text) {
    const td = document.createElement('td');
    td.textContent = text || '';     
    return td;
}

function renderRows(members) {
    tbody.innerHTML = '';
    if (members.length === 0) {
        tbody.appendChild(messageRow('No members found.'));
        return;
    }
    members.forEach(function (m) {
        const tr = document.createElement('tr');
        tr.appendChild(cell(m.real_name));
        tr.appendChild(cell(m.gamertag));
        tr.appendChild(cell(m.email));
        tr.appendChild(cell(m.program));
        tr.appendChild(cell(m.favorite_game));

        const platformTd = document.createElement('td');
        const badge = document.createElement('span');
        badge.className = 'badge text-bg-secondary';
        badge.textContent = m.gaming_platform || '';
        platformTd.appendChild(badge);
        tr.appendChild(platformTd);

        const actions = document.createElement('td');
        actions.className = 'text-end table-actions';

        const edit = document.createElement('a');
        edit.href = 'members.php?action=edit&id=' + encodeURIComponent(m.member_id);
        edit.className = 'btn btn-sm btn-outline-primary';
        edit.textContent = 'Edit';

        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'btn btn-sm btn-outline-danger';
        del.textContent = 'Delete';
        del.setAttribute('data-bs-toggle', 'modal');
        del.setAttribute('data-bs-target', '#deleteModal');
        del.setAttribute('data-id', m.member_id);
        del.setAttribute('data-name', m.real_name);

        actions.appendChild(edit);
        actions.appendChild(del);
        tr.appendChild(actions);
        tbody.appendChild(tr);
    });
}
</script>
<?php endif; ?>

<?php require 'footer.php'; ?>
