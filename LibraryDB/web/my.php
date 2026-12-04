<?php
/*
 * my.php  (a signed-in user's own items)
 *
 * WHAT THIS FILE DOES
 * Shows the signed-in user:
 *   1. what they have checked out now, with due dates
 *   2. what they have reserved, with a button to remove each reservation
 *   3. the check out requests they have made, with a button to cancel each
 *   4. their fines
 *   5. a form to update their contact info (name, email, phone)
 * Every query filters on the user_id from the session, so a user only ever sees
 * and changes their own rows.
 */
require_once __DIR__ . "/db.php";
require_login();

$user_id = me()["user_id"];
$error = "";
$message = "";

// ---- Section 1: handle the two forms ----
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $action = $_POST["action"] ?? "";
    if ($action == "cancel") {
        $removed = run(
            "DELETE FROM reservation WHERE book_id = ? AND user_id = ?",
            "ii",
            [(int) ($_POST["book_id"] ?? 0), $user_id]
        );
        $message = $removed ? "Reservation removed." : "";
    } elseif ($action == "cancel_request") {
        $removed = run(
            "DELETE FROM checkout_request WHERE request_id = ? AND user_id = ?",
            "ii",
            [(int) ($_POST["request_id"] ?? 0), $user_id]
        );
        $message = $removed ? "Request cancelled." : "";
    } elseif ($action == "contact") {
        $name = trim($_POST["name"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $phone = trim($_POST["phone"] ?? "");
        if ($name === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "A name and a valid email are required.";
        } else {
            run(
                "UPDATE user SET name = ?, email = ?, phone = NULLIF(?, '') WHERE user_id = ?",
                "sssi",
                [$name, $email, $phone, $user_id]
            );
            $message = "Contact info saved.";
        }
    }
}

// ---- Section 2: read this user's rows ----
// checkout joined to book for the titles. return_date IS NULL = still out.
$checked_out = rows(
    "SELECT b.title, b.format, c.checkout_date, c.due_date, c.due_date < CURDATE() AS overdue
     FROM checkout c JOIN book b ON b.book_id = c.book_id
     WHERE c.user_id = ? AND c.return_date IS NULL
     ORDER BY c.due_date",
    "i",
    [$user_id]
);
// reservation joined to the view, so the page can say whether a copy is back yet
$reserved = rows(
    "SELECT s.book_id, s.title, s.format, r.reserved_date, s.copies_available, s.next_due
     FROM reservation r JOIN book_status s ON s.book_id = r.book_id
     WHERE r.user_id = ?
     ORDER BY r.reserved_date",
    "i",
    [$user_id]
);
// check out requests this user has made that the admin has not handled yet
$requests = rows(
    "SELECT q.request_id, b.title, b.format, q.requested_date
     FROM checkout_request q JOIN book b ON b.book_id = q.book_id
     WHERE q.user_id = ?
     ORDER BY q.requested_date",
    "i",
    [$user_id]
);
$fines = rows("SELECT amount, reason, issued_date, paid_date FROM fine WHERE user_id = ? ORDER BY issued_date DESC", "i", [$user_id]);
$contact = rows("SELECT name, email, phone FROM user WHERE user_id = ?", "i", [$user_id])[0];

// ---- Section 3: output ----
page_header("My items");
show_messages($error, $message);
?>
<h2>Checked out</h2>
<?php if (!$checked_out): ?><p class="hint">Nothing checked out.</p><?php else: ?>
<table>
<tr><th>Title</th><th>Format</th><th>Checked out</th><th>Due</th></tr>
<?php foreach ($checked_out as $row): ?>
<tr>
    <td><?php echo h($row["title"]); ?></td>
    <td><?php echo h($row["format"]); ?></td>
    <td><?php echo h($row["checkout_date"]); ?></td>
    <td><?php echo h($row["due_date"]); ?><?php if ($row["overdue"]): ?> <span class="error">overdue</span><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Reserved</h2>
<?php if (!$reserved): ?><p class="hint">No reservations.</p><?php else: ?>
<table>
<tr><th>Title</th><th>Format</th><th>Reserved on</th><th>Status</th><th></th></tr>
<?php foreach ($reserved as $row): ?>
<tr>
    <td><?php echo h($row["title"]); ?></td>
    <td><?php echo h($row["format"]); ?></td>
    <td><?php echo h($row["reserved_date"]); ?></td>
    <td><?php echo $row["copies_available"] > 0 ? "Ready for pickup" : "Checked out, due back " . h($row["next_due"]); ?></td>
    <td>
        <form class="inline" method="post">
            <input type="hidden" name="book_id" value="<?php echo $row["book_id"]; ?>">
            <button type="submit" name="action" value="cancel">Remove reservation</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Check out requests</h2>
<?php if (!$requests): ?><p class="hint">No requests. Use Request check out on the Search page.</p><?php else: ?>
<table>
<tr><th>Title</th><th>Format</th><th>Requested on</th><th></th></tr>
<?php foreach ($requests as $row): ?>
<tr>
    <td><?php echo h($row["title"]); ?></td>
    <td><?php echo h($row["format"]); ?></td>
    <td><?php echo h($row["requested_date"]); ?></td>
    <td>
        <form class="inline" method="post">
            <input type="hidden" name="request_id" value="<?php echo $row["request_id"]; ?>">
            <button type="submit" name="action" value="cancel_request">Cancel request</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Fines</h2>
<?php if (!$fines): ?><p class="hint">No fines.</p><?php else: ?>
<table>
<tr><th>Amount</th><th>Reason</th><th>Issued</th><th>Paid</th></tr>
<?php foreach ($fines as $row): ?>
<tr>
    <td>$<?php echo h($row["amount"]); ?></td>
    <td><?php echo h($row["reason"]); ?></td>
    <td><?php echo h($row["issued_date"]); ?></td>
    <td><?php echo $row["paid_date"] ? h($row["paid_date"]) : "<span class=\"error\">unpaid</span>"; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Contact info</h2>
<form class="stacked" method="post">
    <label>Full name <input type="text" name="name" maxlength="80" required value="<?php echo h($contact["name"]); ?>"></label>
    <label>Email <input type="email" name="email" maxlength="100" required value="<?php echo h($contact["email"]); ?>"></label>
    <label>Phone <input type="text" name="phone" maxlength="20" value="<?php echo h($contact["phone"]); ?>"></label>
    <br>
    <button type="submit" name="action" value="contact">Save</button>
</form>
<?php
page_footer();
