<?php
// events.php - event features
//
//   events.php                     list + search + register buttons   (any user)
//   events.php?action=add          add form                           (admin)
//   events.php?action=edit&id=3    edit form                          (admin)
//   POST action=save               create / update an event           (admin)
//   POST action=delete             delete an event                    (admin)
require 'auth.php';
require 'db.php';
require_login();

$view   = 'list';       
$errors = [];
$editId = 0;
$event  = ['event_name' => '', 'game_title' => '', 'event_date' => '', 'location' => '', 'max_players' => ''];

// post
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    csrf_check();
    $postAction = $_POST['action'] ?? '';

    
    if ($postAction === 'save') {
        $editId = (int)($_POST['event_id'] ?? 0);
        $isEdit = $editId > 0;

        $event = [
            'event_name'  => trim($_POST['event_name'] ?? ''),
            'game_title'  => trim($_POST['game_title'] ?? ''),
            'event_date'  => trim($_POST['event_date'] ?? ''),
            'location'    => trim($_POST['location'] ?? ''),
            'max_players' => trim($_POST['max_players'] ?? ''),
        ];

        if ($event['event_name'] === '' || strlen($event['event_name']) > 100) {
            $errors[] = 'Please enter an event name (up to 100 characters).';
        }
        if ($event['game_title'] === '' || strlen($event['game_title']) > 100) {
            $errors[] = 'Please enter a game title (up to 100 characters).';
        }
        if (strlen($event['location']) > 100) {
            $errors[] = 'Location must be 100 characters or fewer.';
        }

        
        $dbDate = null;
        $dt = DateTime::createFromFormat('Y-m-d\TH:i', $event['event_date']);
        $dtErrors = DateTime::getLastErrors();
        if (!$dt || ($dtErrors && ($dtErrors['warning_count'] || $dtErrors['error_count']))) {
            $errors[] = 'Please choose a valid date and time.';
        } else {
            $dbDate = $dt->format('Y-m-d H:i:s');
        }

        $maxPlayers = filter_var($event['max_players'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($maxPlayers === false) {
            $errors[] = 'Max players must be a whole number from 1 to 1000.';
        }

        
        if ($isEdit && $maxPlayers !== false) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM registrations WHERE event_id = ?');
            $stmt->execute([$editId]);
            $already = (int)$stmt->fetchColumn();
            if ($maxPlayers < $already) {
                $errors[] = "Max players can't be lower than the $already member(s) already registered.";
            }
        }

        if (!$errors) {
            try {
                if ($isEdit) {
                    $stmt = $pdo->prepare('SELECT event_id FROM events WHERE event_id = ?');
                    $stmt->execute([$editId]);
                    if (!$stmt->fetchColumn()) {
                        flash('danger', 'Event not found.');
                        header('Location: events.php');
                        exit;
                    }

                    $stmt = $pdo->prepare(
                        'UPDATE events
                         SET event_name = ?, game_title = ?, event_date = ?, location = ?, max_players = ?
                         WHERE event_id = ?'
                    );
                    $stmt->execute([$event['event_name'], $event['game_title'], $dbDate, $event['location'], $maxPlayers, $editId]);
                    flash('success', 'Event updated.');
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO events (event_name, game_title, event_date, location, max_players)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$event['event_name'], $event['game_title'], $dbDate, $event['location'], $maxPlayers]);
                    flash('success', 'Event added.');
                }
                header('Location: events.php');
                exit;
            } catch (PDOException $e) {
                error_log('Event save failed: ' . $e->getMessage());
                $errors[] = 'Could not save the event. Please try again.';
            }
        }

        
        $view = 'form';
    }

    
    elseif ($postAction === 'delete') {
        $id = (int)($_POST['event_id'] ?? 0);

        $stmt = $pdo->prepare('SELECT event_name FROM events WHERE event_id = ?');
        $stmt->execute([$id]);
        $name = $stmt->fetchColumn();

        if ($name === false) {
            flash('danger', 'Event not found.');
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM registrations WHERE event_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM events WHERE event_id = ?')->execute([$id]);
                $pdo->commit();
                flash('success', 'Deleted event "' . $name . '".');
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Event delete failed: ' . $e->getMessage());
                flash('danger', 'Could not delete the event. Please try again.');
            }
        }
        header('Location: events.php');
        exit;
    }

    else {
        header('Location: events.php');
        exit;
    }
}

// get
elseif (in_array($_GET['action'] ?? '', ['add', 'edit'], true)) {
    require_admin();
    $view = 'form';

    if ($_GET['action'] === 'edit') {
        $editId = (int)($_GET['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM events WHERE event_id = ?');
        $stmt->execute([$editId]);
        $row = $stmt->fetch();

        if (!$row) {
            flash('danger', 'Event not found.');
            header('Location: events.php');
            exit;
        }
        $event = [
            'event_name'  => $row['event_name'],
            'game_title'  => $row['game_title'],
            'event_date'  => date('Y-m-d\TH:i', strtotime($row['event_date'])),
            'location'    => (string)$row['location'],
            'max_players' => (string)$row['max_players'],
        ];
    }
}


$flash = null;
if ($view === 'list') {
    $q = trim($_GET['q'] ?? '');
    $like = '%' . $q . '%';

   
    $stmt = $pdo->prepare(
        'SELECT e.event_id, e.event_name, e.game_title, e.event_date, e.location, e.max_players,
                COUNT(r.registration_id) AS registered
         FROM events e
         LEFT JOIN registrations r ON r.event_id = e.event_id
         WHERE e.event_name LIKE ? OR e.game_title LIKE ? OR e.location LIKE ?
         GROUP BY e.event_id
         ORDER BY e.event_date ASC'
    );
    $stmt->execute([$like, $like, $like]);
    $events = $stmt->fetchAll();

    
    $stmt = $pdo->prepare('SELECT member_id FROM members WHERE user_id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $memberId = $stmt->fetchColumn() ?: null;

    $mine = [];
    if ($memberId) {
        $stmt = $pdo->prepare('SELECT event_id FROM registrations WHERE member_id = ?');
        $stmt->execute([$memberId]);
        $mine = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $flash = get_flash();
}

function val(array $a, string $k): string
{
    return htmlspecialchars((string)($a[$k] ?? ''));
}

$pageTitle = $view === 'form' ? ($editId > 0 ? 'Edit Event' : 'Add Event') : 'Events';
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

                <form method="post" action="events.php" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save">
                    <?php if ($editId > 0): ?>
                        <input type="hidden" name="event_id" value="<?= $editId ?>">
                    <?php endif; ?>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="event_name" class="form-label">Event Name</label>
                            <input type="text" class="form-control" id="event_name" name="event_name"
                                   value="<?= val($event, 'event_name') ?>" maxlength="100" required>
                            <div class="invalid-feedback">Please enter an event name.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="game_title" class="form-label">Game Title</label>
                            <input type="text" class="form-control" id="game_title" name="game_title"
                                   value="<?= val($event, 'game_title') ?>" maxlength="100" required>
                            <div class="invalid-feedback">Please enter the game title.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="event_date" class="form-label">Date and Time</label>
                            <input type="datetime-local" class="form-control" id="event_date" name="event_date"
                                   value="<?= val($event, 'event_date') ?>" required>
                            <div class="invalid-feedback">Please choose a date and time.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="location" class="form-label">Location</label>
                            <input type="text" class="form-control" id="location" name="location"
                                   value="<?= val($event, 'location') ?>" maxlength="100">
                        </div>

                        <div class="col-md-6">
                            <label for="max_players" class="form-label">Max Players</label>
                            <input type="number" class="form-control" id="max_players" name="max_players"
                                   value="<?= val($event, 'max_players') ?>" min="1" max="1000" required>
                            <div class="invalid-feedback">Enter a number from 1 to 1000.</div>
                        </div>
                    </div>

                    <div class="mt-4 d-flex gap-2">
                        <button type="submit" class="btn btn-primary">Save</button>
                        <a href="events.php" class="btn btn-outline-secondary">Cancel</a>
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
    <h1 class="h3 mb-0">Events</h1>
    <?php if ($isAdmin): ?>
        <a href="events.php?action=add" class="btn btn-success"><i class="bi bi-plus-lg"></i> Add Event</a>
    <?php endif; ?>
</div>

<?php if ($flash): ?>
    <div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($flash['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>


<div id="alertArea"></div>

<?php if (!$memberId): ?>
    <div class="alert alert-warning">
        Your account has no member profile, so you can browse events but not register for them.
    </div>
<?php endif; ?>

<!-- Search -->
<form class="row g-2 mb-3" method="get" action="events.php">
    <div class="col-12 col-md-6 col-lg-4">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" name="q" class="form-control"
                   placeholder="Search events or games..." value="<?= htmlspecialchars($q) ?>">
            <button class="btn btn-outline-secondary" type="submit">Search</button>
        </div>
    </div>
    <?php if ($q !== ''): ?>
        <div class="col-auto"><a href="events.php" class="btn btn-link">Clear</a></div>
    <?php endif; ?>
</form>

<?php if (!$events): ?>
    <div class="alert alert-info">No events found.</div>
<?php endif; ?>


<div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-3" id="eventGrid"
     data-csrf="<?= htmlspecialchars(csrf_token()) ?>">
    <?php foreach ($events as $e):
        $registered = (int)$e['registered'];
        $max        = max(1, (int)$e['max_players']);
        $isFull     = $registered >= $max;
        $percent    = min(100, (int)round($registered / $max * 100));
        $ts         = strtotime($e['event_date']);
        $isPast     = $ts < time();
        $joined     = isset($mine[$e['event_id']]);
    ?>
    <div class="col">
        <div class="card h-100 shadow-sm">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <h2 class="h5 card-title"><?= htmlspecialchars($e['event_name']) ?></h2>
                    <?php if ($isPast): ?><span class="badge text-bg-secondary">Past</span><?php endif; ?>
                </div>
                <h3 class="h6 card-subtitle mb-3 text-muted"><?= htmlspecialchars($e['game_title']) ?></h3>
                <p class="mb-1"><i class="bi bi-calendar-event"></i> <?= htmlspecialchars(date('D, M j, Y \a\t g:i A', $ts)) ?></p>
                <p class="mb-3"><i class="bi bi-geo-alt"></i> <?= htmlspecialchars($e['location'] ?? '') ?></p>

                <div class="small mb-1 reg-count"><?= $registered ?> / <?= (int)$e['max_players'] ?> players</div>
                <div class="progress" role="progressbar" aria-valuenow="<?= $percent ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="progress-bar <?= $isFull ? 'bg-danger' : '' ?>" style="width: <?= $percent ?>%"></div>
                </div>
            </div>

            <div class="card-footer bg-white d-flex flex-wrap gap-2">
                <?php if ($joined): ?>
                    <button class="btn btn-success btn-sm" disabled><i class="bi bi-check-lg"></i> Registered</button>
                <?php elseif ($isPast): ?>
                    <button class="btn btn-secondary btn-sm" disabled>Closed</button>
                <?php elseif ($isFull): ?>
                    <button class="btn btn-secondary btn-sm" disabled>Full</button>
                <?php elseif (!$memberId): ?>
                    <button class="btn btn-secondary btn-sm" disabled>No member profile</button>
                <?php else: ?>
                    <button class="btn btn-primary btn-sm btn-register" data-event-id="<?= (int)$e['event_id'] ?>">Register</button>
                <?php endif; ?>

                <?php if ($isAdmin): ?>
                    <a href="events.php?action=edit&id=<?= (int)$e['event_id'] ?>" class="btn btn-outline-primary btn-sm">Edit</a>
                    <button type="button" class="btn btn-outline-danger btn-sm"
                            data-bs-toggle="modal" data-bs-target="#deleteModal"
                            data-id="<?= (int)$e['event_id'] ?>"
                            data-name="<?= htmlspecialchars($e['event_name']) ?>">Delete</button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($isAdmin): ?>

<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post" action="events.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="deleteModalLabel">Delete event?</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    Are you sure you want to delete <strong id="deleteName"></strong>?
                    All registrations for it will be removed too. This cannot be undone.
                    <input type="hidden" name="event_id" id="deleteId">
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
</script>
<?php endif; ?>

<script>

const grid = document.getElementById('eventGrid');
const alertArea = document.getElementById('alertArea');

grid.addEventListener('click', function (e) {
    const btn = e.target.closest('.btn-register');
    if (btn) { registerFor(btn); }
});

function showAlert(message, type) {
    alertArea.innerHTML = '';
    const div = document.createElement('div');
    div.className = 'alert alert-' + type + ' alert-dismissible fade show';
    div.setAttribute('role', 'alert');
    div.textContent = message;                       // textContent keeps this XSS-safe
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close';
    close.setAttribute('data-bs-dismiss', 'alert');
    close.setAttribute('aria-label', 'Close');
    div.appendChild(close);
    alertArea.appendChild(div);
}

function registerFor(btn) {
    const original = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Registering...';

    const body = new FormData();
    body.append('csrf_token', grid.dataset.csrf);
    body.append('event_id', btn.dataset.eventId);

    fetch('register_event.php', { method: 'POST', body: body })
        .then(function (res) {
            return res.json().then(function (data) { return { ok: res.ok, data: data }; });
        })
        .then(function (result) {
            const data = result.data;
            if (result.ok && data.ok) {
                btn.classList.remove('btn-primary', 'btn-register');
                btn.classList.add('btn-success');
                btn.textContent = 'Registered';

                const card = btn.closest('.card');
                card.querySelector('.reg-count').textContent = data.registered + ' / ' + data.max + ' players';
                const bar = card.querySelector('.progress-bar');
                const pct = Math.min(100, Math.round(data.registered / data.max * 100));
                bar.style.width = pct + '%';
                bar.parentElement.setAttribute('aria-valuenow', pct);
                if (data.full) { bar.classList.add('bg-danger'); }

                showAlert(data.message, 'success');
            } else {
                btn.disabled = false;
                btn.textContent = original;
                showAlert(data.message || 'Something went wrong.', 'danger');
            }
        })
        .catch(function () {
            btn.disabled = false;
            btn.textContent = original;
            showAlert('Could not reach the server. Please try again.', 'danger');
        });
}
</script>
<?php endif; ?>

<?php require 'footer.php'; ?>
