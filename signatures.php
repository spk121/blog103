<?php
declare(strict_types=1);

/**
 * Guest book moderation: read what visitors wrote on gopher, and delete
 * entries one at a time or everything from one sender.
 */

require __DIR__ . '/config.php';
require APP_ROOT . '/guestbook.php';
require APP_ROOT . '/layout.php';

require_login();

const SIGNATURES_SHOWN = 300;

if (is_post()) {
    csrf_verify();

    try {
        switch (post_str('action')) {
            case 'delete':
                guestbook_delete(post_int('id'));
                flash('ok', 'Entry deleted.');
                break;

            case 'delete_sender':
                $sender = post_str('sender');
                $gone   = preg_match('/^[0-9a-f]{16}$/', $sender) ? guestbook_delete_sender($sender) : 0;
                flash('ok', 'Deleted ' . $gone . ($gone === 1 ? ' entry' : ' entries') . ' from that sender.');
                break;

            default:
                flash('error', 'Unknown action.');
        }
    } catch (GuestbookUnavailable $e) {
        flash('error', $e->getMessage());
    } catch (PDOException $e) {
        error_log('guestbook: ' . $e);
        flash('error', 'The guest book database is unavailable. See “The guest book” in README.md.');
    }
    redirect('signatures.php');
}

$entries = [];
$perSender = [];
$problem = '';
try {
    $entries = guestbook_recent(SIGNATURES_SHOWN);
    $perSender = guestbook_sender_counts();
} catch (GuestbookUnavailable $e) {
    $problem = $e->getMessage();
} catch (PDOException $e) {
    error_log('guestbook: ' . $e);
    $entries = [];
    $problem = 'The guest book database is unavailable.';
}

page_head('Guest book', 'guestbook');
page_title('Guest book');
?>

<?php if (!GUESTBOOK_ENABLED): ?>
  <p class="note note-warn">The guest book is turned off (GUESTBOOK_ENABLED in config.php).</p>
<?php endif; ?>

<?php if ($problem !== ''): ?>
  <p class="note note-error" role="alert"><?= h($problem) ?></p>
  <p>The guest book needs a directory both the web server and the gopher server can write.
     See “The guest book” in README.md.</p>
<?php elseif ($entries === []): ?>
  <div class="empty"><p>No one has signed the guest book yet.</p></div>
<?php else: ?>
  <p class="panel-note">
    The <?= count($entries) ?> most recent entries, as gopher visitors see them:
    swear words masked. The newest <?= GUESTBOOK_SHOW ?> are shown on gopher.
  </p>
  <table class="ledger">
    <thead>
      <tr>
        <th scope="col" class="col-date">Signed</th>
        <th scope="col">Entry</th>
        <th scope="col" class="col-actions"><span class="visually-hidden">Actions</span></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($entries as $entry):
        $count = $perSender[$entry['sender']] ?? 1;
    ?>
      <tr>
        <td class="col-date"><?= h(fmt_datetime($entry['created_at'])) ?></td>
        <td>
          <strong><?= h($entry['name'] !== null ? guestbook_filter($entry['name']) : 'Anonymous') ?></strong>
          <span class="entry-preview"><?= h(guestbook_filter($entry['message'])) ?></span>
        </td>
        <td class="col-actions">
          <div class="rowactions">
            <form method="post" action="signatures.php">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $entry['id'] ?>">
              <button type="submit" class="btn btn-danger">Delete</button>
            </form>
            <?php if ($count > 1): ?>
              <form method="post" action="signatures.php"
                    onsubmit="return confirm(<?= h(js('Delete all entries from this sender?')) ?>);">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_sender">
                <input type="hidden" name="sender" value="<?= h($entry['sender']) ?>">
                <button type="submit" class="btn btn-quiet">Delete all <?= $count ?> from this sender</button>
              </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>

<?php page_foot(); ?>
