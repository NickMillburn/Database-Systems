<?php
/*
 * index.php  (search the library and reserve)
 *
 * WHAT THIS FILE DOES
 * Anyone can search the books and see whether each one is available.
 * A signed-in patron also gets a button on each row:
 *   Reserve             when every copy is checked out and nobody has reserved it
 *   Remove reservation  when the reservation on it is their own
 *   Request check out   when a copy is on the shelf. This adds a row to
 *                       checkout_request, which the admin sees on the admin desk.
 *   Cancel request      when they have already requested it
 *
 * THE RESERVE RULES (checked here on the server, not only by hiding the button)
 *   1. a book that already has a reservation cannot be reserved again
 *   2. a book with a copy on the shelf cannot be reserved
 * Rule 1 is also enforced by the database: reservation.book_id is the primary
 * key, so a second INSERT for the same book fails.
 */
require_once __DIR__ . "/db.php";

$user = me();
$is_patron = $user && $user["role"] === "patron";
$error = "";
$message = "";

// ---- Section 1: handle the Reserve / Remove reservation buttons ----
if ($_SERVER["REQUEST_METHOD"] == "POST" && $is_patron) {
    $book_id = (int) ($_POST["book_id"] ?? 0);
    $action = $_POST["action"] ?? "";

    if ($action == "reserve") {
        $book = rows("SELECT title, copies_available, reserved_by FROM book_status WHERE book_id = ?", "i", [$book_id]);
        if (!$book) {
            $error = "That book does not exist.";
        } elseif ($book[0]["reserved_by"] !== null) {
            $error = $book[0]["title"] . " is already reserved.";
        } elseif ($book[0]["copies_available"] > 0) {
            $error = $book[0]["title"] . " is on the shelf, so it cannot be reserved.";
        } else {
            try {
                run(
                    "INSERT INTO reservation (book_id, user_id, reserved_date) VALUES (?, ?, CURDATE())",
                    "ii",
                    [$book_id, $user["user_id"]]
                );
                $message = "Reserved " . $book[0]["title"] . ".";
            } catch (mysqli_sql_exception $e) {
                // someone else reserved it in the moment between the check and the insert
                $error = $book[0]["title"] . " is already reserved.";
            }
        }
    } elseif ($action == "cancel") {
        // user_id is in the WHERE, so a patron can only remove their own reservation
        $removed = run("DELETE FROM reservation WHERE book_id = ? AND user_id = ?", "ii", [$book_id, $user["user_id"]]);
        $message = $removed ? "Reservation removed." : "";
    } elseif ($action == "request") {
        // ask the admin to check this book out to me. Only for a book that is on the shelf.
        $book = rows("SELECT title, copies_available, reserved_by FROM book_status WHERE book_id = ?", "i", [$book_id]);
        if (!$book) {
            $error = "That book does not exist.";
        } elseif ($book[0]["copies_available"] < 1 || $book[0]["reserved_by"] !== null) {
            $error = $book[0]["title"] . " is not on the shelf, so it cannot be requested.";
        } else {
            try {
                run(
                    "INSERT INTO checkout_request (user_id, book_id, requested_date) VALUES (?, ?, CURDATE())",
                    "ii",
                    [$user["user_id"], $book_id]
                );
                $message = "Requested " . $book[0]["title"] . ". An admin will check it out to you.";
            } catch (mysqli_sql_exception $e) {
                // UNIQUE (user_id, book_id) refused a second request for the same book
                $error = "You have already requested " . $book[0]["title"] . ".";
            }
        }
    } elseif ($action == "cancel_request") {
        $removed = run("DELETE FROM checkout_request WHERE book_id = ? AND user_id = ?", "ii", [$book_id, $user["user_id"]]);
        $message = $removed ? "Request cancelled." : "";
    }
}

// the books this patron has already asked for, so those rows show Cancel request
$requested = [];
if ($is_patron) {
    $requested = array_column(
        rows("SELECT book_id FROM checkout_request WHERE user_id = ?", "i", [$user["user_id"]]),
        "book_id"
    );
}

// ---- Section 2: read the search fields from the URL ----
$title     = trim($_GET["title"] ?? "");
$author    = trim($_GET["author"] ?? "");
$isbn      = trim($_GET["isbn"] ?? "");
$genre     = trim($_GET["genre"] ?? "");
$format    = $_GET["format"] ?? "";
$pub_year  = (int) ($_GET["pub_year"] ?? 0);
$available = isset($_GET["available"]);

// ---- Section 3: build the WHERE clause ----
// Each field that is filled in adds one condition, one bind letter and one value.
// "1" is a condition that is always true, so the list is never empty.
$where = ["1"];
$types = "";
$params = [];
foreach (["title" => $title, "author" => $author, "isbn" => $isbn, "genre" => $genre] as $column => $value) {
    if ($value !== "") {
        // LIKE with % on both sides matches the text anywhere in the column
        $where[] = "$column LIKE CONCAT('%', ?, '%')";
        $types .= "s";
        $params[] = $value;
    }
}
if (in_array($format, ["Book", "eBook", "Tape"])) {
    $where[] = "format = ?";
    $types .= "s";
    $params[] = $format;
}
if ($pub_year) {
    $where[] = "pub_year = ?";
    $types .= "i";
    $params[] = $pub_year;
}
if ($available) {
    $where[] = "copies_available > 0 AND reserved_by IS NULL";
}

// ---- Section 4: run the search against the book_status view ----
$books = rows(
    "SELECT * FROM book_status WHERE " . implode(" AND ", $where) . " ORDER BY title, format",
    $types,
    $params
);

// ---- Section 5: output ----
page_header("Search the library");
show_messages($error, $message);
?>
<form method="get" action="index.php">
    <label>Title <input type="text" name="title" value="<?php echo h($title); ?>"></label>
    <label>Author <input type="text" name="author" value="<?php echo h($author); ?>"></label>
    <label>ISBN <input type="text" name="isbn" value="<?php echo h($isbn); ?>"></label>
    <label>Genre <input type="text" name="genre" value="<?php echo h($genre); ?>"></label>
    <label>Format
        <select name="format">
            <option value="">any</option>
            <?php foreach (["Book", "eBook", "Tape"] as $option): ?>
                <option<?php echo $format == $option ? " selected" : ""; ?>><?php echo $option; ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Year <input type="number" name="pub_year" style="width:80px" value="<?php echo $pub_year ?: ""; ?>"></label>
    <label><input type="checkbox" name="available"<?php echo $available ? " checked" : ""; ?>> Available now</label>
    <button type="submit">Search</button>
    <a href="index.php">Clear</a>
</form>

<p class="hint"><?php echo count($books); ?> result(s).
<?php if (!$user): ?>Log in as a patron to request an available item or reserve a checked-out one.<?php endif; ?></p>

<table>
<tr><th>Title</th><th>Author</th><th>Format</th><th>Genre</th><th>Year</th><th>ISBN</th>
    <th>Copies in</th><th>Status</th><th>Due back</th><th></th></tr>
<?php foreach ($books as $book): ?>
<tr>
    <td><?php echo h($book["title"]); ?></td>
    <td><?php echo h($book["author"]); ?></td>
    <td><?php echo h($book["format"]); ?></td>
    <td><?php echo h($book["genre"]); ?></td>
    <td><?php echo h($book["pub_year"]); ?></td>
    <td><?php echo h($book["isbn"]); ?></td>
    <td><?php echo h($book["copies_available"]); ?> of <?php echo h($book["copies_owned"]); ?></td>
    <td><?php echo h(book_status($book)); ?></td>
    <td><?php echo h($book["next_due"] ?? ""); ?></td>
    <td>
    <?php if ($is_patron && $book["reserved_by"] == $user["user_id"]): ?>
        <form class="inline" method="post">
            <input type="hidden" name="book_id" value="<?php echo $book["book_id"]; ?>">
            <button type="submit" name="action" value="cancel">Remove reservation</button>
        </form>
    <?php elseif ($is_patron && $book["reserved_by"] === null && $book["copies_available"] < 1): ?>
        <form class="inline" method="post">
            <input type="hidden" name="book_id" value="<?php echo $book["book_id"]; ?>">
            <button type="submit" name="action" value="reserve">Reserve</button>
        </form>
    <?php elseif ($is_patron && in_array($book["book_id"], $requested)): ?>
        <form class="inline" method="post">
            <input type="hidden" name="book_id" value="<?php echo $book["book_id"]; ?>">
            <button type="submit" name="action" value="cancel_request">Cancel request</button>
        </form>
    <?php elseif ($is_patron && $book["reserved_by"] === null && $book["copies_available"] > 0): ?>
        <form class="inline" method="post">
            <input type="hidden" name="book_id" value="<?php echo $book["book_id"]; ?>">
            <button type="submit" name="action" value="request">Request check out</button>
        </form>
    <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php
page_footer();
