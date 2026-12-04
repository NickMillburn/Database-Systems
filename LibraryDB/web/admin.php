<?php
/*
 * admin.php  (the admin desk)
 *
 * WHAT THIS FILE DOES
 * Only an admin can open this page (require_admin() sends everyone else to the
 * login page). It is the only place books are checked in and out. Four actions:
 *
 *   check_out   INSERT a checkout row. Allowed only when a copy is on the shelf.
 *               If the book is reserved it can only go to the patron who
 *               reserved it, and their reservation is deleted in the same
 *               transaction (the reservation has been fulfilled).
 *   check_in    UPDATE the checkout row: fill in return_date. If the book came
 *               back late, INSERT an overdue fine in the same transaction.
 *   remove      DELETE a reservation.
 *   remove_request  DELETE a patron's check out request.
 *
 * The "Check out requests" table lists what patrons asked for on the Search
 * page. Its "Check out to ..." button runs the same check_out action, which
 * also deletes the request.
 *
 * A transaction means both statements succeed or neither does.
 */
require_once __DIR__ . "/db.php";
require_admin();

$error = "";
$message = "";

// ---- Section 1: handle the buttons ----
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $action = $_POST["action"] ?? "";
    try {
        if ($action == "check_out") {
            $book_id = (int) ($_POST["book_id"] ?? 0);
            $user_id = (int) ($_POST["user_id"] ?? 0);
            $book = rows("SELECT title, copies_available, reserved_by FROM book_status WHERE book_id = ?", "i", [$book_id]);
            if (!$book || !$user_id) {
                $error = "Pick a book and a patron.";
            } elseif ($book[0]["copies_available"] < 1) {
                $error = "No copy of " . $book[0]["title"] . " is on the shelf.";
            } elseif ($book[0]["reserved_by"] !== null && $book[0]["reserved_by"] != $user_id) {
                $error = $book[0]["title"] . " is reserved for another patron.";
            } else {
                db()->begin_transaction();
                run(
                    "INSERT INTO checkout (user_id, book_id, checkout_date, due_date)
                     VALUES (?, ?, CURDATE(), CURDATE() + INTERVAL " . LOAN_DAYS . " DAY)",
                    "ii",
                    [$user_id, $book_id]
                );
                // if this patron had it reserved, the reservation is now fulfilled
                run("DELETE FROM reservation WHERE book_id = ? AND user_id = ?", "ii", [$book_id, $user_id]);
                // and if they had asked for it, the request has been handled
                run("DELETE FROM checkout_request WHERE book_id = ? AND user_id = ?", "ii", [$book_id, $user_id]);
                db()->commit();
                $message = "Checked out " . $book[0]["title"] . ". Due in " . LOAN_DAYS . " days.";
            }
        } elseif ($action == "check_in") {
            $checkout_id = (int) ($_POST["checkout_id"] ?? 0);
            // DATEDIFF gives how many days past the due date today is (negative = not late)
            $out = rows(
                "SELECT user_id, DATEDIFF(CURDATE(), due_date) AS days_late
                 FROM checkout WHERE checkout_id = ? AND return_date IS NULL",
                "i",
                [$checkout_id]
            );
            if (!$out) {
                $error = "That item is not checked out.";
            } else {
                db()->begin_transaction();
                run("UPDATE checkout SET return_date = CURDATE() WHERE checkout_id = ?", "i", [$checkout_id]);
                $message = "Checked in.";
                if ($out[0]["days_late"] > 0) {
                    $amount = $out[0]["days_late"] * FINE_PER_DAY;
                    run(
                        "INSERT INTO fine (user_id, amount, reason, issued_date) VALUES (?, ?, 'overdue', CURDATE())",
                        "id",
                        [$out[0]["user_id"], $amount]
                    );
                    $message .= " It was " . $out[0]["days_late"] . " day(s) late, so a $"
                              . number_format($amount, 2) . " fine was added.";
                }
                db()->commit();
            }
        } elseif ($action == "remove") {
            $removed = run("DELETE FROM reservation WHERE book_id = ?", "i", [(int) ($_POST["book_id"] ?? 0)]);
            $message = $removed ? "Reservation removed." : "";
        } elseif ($action == "remove_request") {
            $removed = run("DELETE FROM checkout_request WHERE request_id = ?", "i", [(int) ($_POST["request_id"] ?? 0)]);
            $message = $removed ? "Request removed." : "";
        }
    } catch (mysqli_sql_exception $e) {
        db()->rollback();
        $error = "Database refused the change: " . $e->getMessage();
    }
}

// ---- Section 2: read what the page shows ----
// books that can go to any patron: a copy is in and nobody has reserved it
$on_shelf = rows("SELECT book_id, title, format FROM book_status
                  WHERE copies_available > 0 AND reserved_by IS NULL ORDER BY title, format");
$patrons = rows("SELECT user_id, username, name FROM user WHERE role = 'patron' ORDER BY name");
// every reservation, with whether a copy is back on the shelf for it
$reservations = rows(
    "SELECT s.book_id, s.title, s.format, s.copies_available, s.next_due,
            r.reserved_date, u.user_id, u.name, u.username
     FROM reservation r
     JOIN book_status s ON s.book_id = r.book_id
     JOIN user u ON u.user_id = r.user_id
     ORDER BY r.reserved_date"
);
// every check out request a patron has made, with whether a copy is still on the shelf
$requests = rows(
    "SELECT q.request_id, q.requested_date, s.book_id, s.title, s.format, s.copies_available, s.reserved_by,
            u.user_id, u.name, u.username
     FROM checkout_request q
     JOIN book_status s ON s.book_id = q.book_id
     JOIN user u ON u.user_id = q.user_id
     ORDER BY q.requested_date, q.request_id"
);
// everything that is out right now: checkout joined to book and user
$checked_out = rows(
    "SELECT c.checkout_id, b.title, b.format, u.name, u.username, c.checkout_date, c.due_date,
            c.due_date < CURDATE() AS overdue
     FROM checkout c
     JOIN book b ON b.book_id = c.book_id
     JOIN user u ON u.user_id = c.user_id
     WHERE c.return_date IS NULL
     ORDER BY c.due_date"
);

// ---- Section 3: output ----
page_header("Admin desk");
show_messages($error, $message);
?>
<h2>Check out an available item</h2>
<form method="post">
    <label>Item
        <select name="book_id">
            <?php foreach ($on_shelf as $book): ?>
                <option value="<?php echo $book["book_id"]; ?>"><?php echo h($book["title"] . " (" . $book["format"] . ")"); ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Patron
        <select name="user_id">
            <?php foreach ($patrons as $patron): ?>
                <option value="<?php echo $patron["user_id"]; ?>"><?php echo h($patron["name"] . " (" . $patron["username"] . ")"); ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit" name="action" value="check_out">Check out</button>
</form>

<h2>Check out requests</h2>
<p class="hint">Patrons ask for an item from the Search page. Check it out to them, or remove the request.</p>
<?php if (!$requests): ?><p class="hint">No requests.</p><?php else: ?>
<table>
<tr><th>Title</th><th>Format</th><th>Patron</th><th>Requested on</th><th></th></tr>
<?php foreach ($requests as $row): ?>
<tr>
    <td><?php echo h($row["title"]); ?></td>
    <td><?php echo h($row["format"]); ?></td>
    <td><?php echo h($row["name"] . " (" . $row["username"] . ")"); ?></td>
    <td><?php echo h($row["requested_date"]); ?></td>
    <td>
        <form class="inline" method="post">
            <input type="hidden" name="request_id" value="<?php echo $row["request_id"]; ?>">
            <input type="hidden" name="book_id" value="<?php echo $row["book_id"]; ?>">
            <input type="hidden" name="user_id" value="<?php echo $row["user_id"]; ?>">
            <?php // the button only shows while the book can still go to this patron ?>
            <?php if ($row["copies_available"] > 0 && ($row["reserved_by"] === null || $row["reserved_by"] == $row["user_id"])): ?>
                <button type="submit" name="action" value="check_out">Check out to <?php echo h($row["username"]); ?></button>
            <?php else: ?>
                <span class="hint">No copy on the shelf</span>
            <?php endif; ?>
            <button type="submit" name="action" value="remove_request">Remove request</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Reservations</h2>
<p class="hint">A reserved item can only be checked out to the patron who reserved it, once a copy is back.</p>
<?php if (!$reservations): ?><p class="hint">No reservations.</p><?php else: ?>
<table>
<tr><th>Title</th><th>Format</th><th>Reserved by</th><th>Reserved on</th><th>Status</th><th></th></tr>
<?php foreach ($reservations as $row): ?>
<tr>
    <td><?php echo h($row["title"]); ?></td>
    <td><?php echo h($row["format"]); ?></td>
    <td><?php echo h($row["name"] . " (" . $row["username"] . ")"); ?></td>
    <td><?php echo h($row["reserved_date"]); ?></td>
    <td><?php echo $row["copies_available"] > 0 ? "On the shelf, waiting for pickup" : "Still checked out, due " . h($row["next_due"]); ?></td>
    <td>
        <form class="inline" method="post">
            <input type="hidden" name="book_id" value="<?php echo $row["book_id"]; ?>">
            <input type="hidden" name="user_id" value="<?php echo $row["user_id"]; ?>">
            <?php if ($row["copies_available"] > 0): ?>
                <button type="submit" name="action" value="check_out">Check out to <?php echo h($row["username"]); ?></button>
            <?php endif; ?>
            <button type="submit" name="action" value="remove">Remove reservation</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Checked out now</h2>
<?php if (!$checked_out): ?><p class="hint">Nothing is checked out.</p><?php else: ?>
<table>
<tr><th>Title</th><th>Format</th><th>Patron</th><th>Checked out</th><th>Due</th><th></th></tr>
<?php foreach ($checked_out as $row): ?>
<tr>
    <td><?php echo h($row["title"]); ?></td>
    <td><?php echo h($row["format"]); ?></td>
    <td><?php echo h($row["name"] . " (" . $row["username"] . ")"); ?></td>
    <td><?php echo h($row["checkout_date"]); ?></td>
    <td><?php echo h($row["due_date"]); ?><?php if ($row["overdue"]): ?> <span class="error">overdue</span><?php endif; ?></td>
    <td>
        <form class="inline" method="post">
            <input type="hidden" name="checkout_id" value="<?php echo $row["checkout_id"]; ?>">
            <button type="submit" name="action" value="check_in">Check in</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
<?php
page_footer();
