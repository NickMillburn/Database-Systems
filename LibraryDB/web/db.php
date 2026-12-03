<?php
/*
 * db.php
 *
 * WHAT THIS FILE DOES
 * The shared toolbox. Every page starts with require_once "db.php".
 *   db()            opens the MySQL connection (once per page load)
 *   rows()          runs a SELECT and returns the rows
 *   run()           runs an INSERT / UPDATE / DELETE and returns how many rows changed
 *   h()             escapes text so it is safe to put in HTML
 *   me()            the signed-in user, or null
 *   sign_in()       remembers a user in the session
 *   require_login() / require_admin()   send the visitor to the login page if they do not qualify
 *   book_status()   turns one row of the book_status view into the status text
 *   page_header() / page_footer()       top and bottom of every page
 *
 * Every query is a prepared statement: the SQL has ? placeholders and the values
 * are sent separately with bind_param, so user input can never run as SQL.
 */

// same login the class pages use
define("DB_HOST", "localhost");
define("DB_USER", "jetson");
define("DB_PASS", "orin");
define("DB_NAME", "library");

// how long a checkout lasts, and the overdue fine per day
define("LOAN_DAYS", 14);
define("FINE_PER_DAY", 0.25);

// make mysqli throw exceptions on errors
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// The session is how the site remembers who is signed in between page loads.
// (seed.php runs from the command line, where there is no session.)
if (PHP_SAPI !== "cli") {
    session_start();
}

function db()
{
    static $conn = null;
    if ($conn === null) {
        try {
            $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
            $conn->set_charset("utf8mb4");
        } catch (mysqli_sql_exception $e) {
            die("Database connection failed: " . htmlspecialchars($e->getMessage()));
        }
    }
    return $conn;
}

// $types is the bind_param string ("i" = integer, "s" = string, "d" = decimal), one letter per ?
function rows($sql, $types = "", $params = [])
{
    $stmt = db()->prepare($sql);
    if ($types !== "") {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $result;
}

function run($sql, $types = "", $params = [])
{
    $stmt = db()->prepare($sql);
    if ($types !== "") {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    return $changed;
}

function h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES);
}

// ---- who is signed in ----
function me()
{
    return $_SESSION["user"] ?? null;
}

// $user is a row from the user table. Only what the pages need is kept.
function sign_in($user)
{
    session_regenerate_id(true);
    $_SESSION["user"] = [
        "user_id" => (int) $user["user_id"],
        "username" => $user["username"],
        "name" => $user["name"],
        "role" => $user["role"],
    ];
}

function is_admin()
{
    $user = me();
    return $user && $user["role"] === "admin";
}

function require_login()
{
    if (!me()) {
        header("Location: login.php");
        exit();
    }
}

function require_admin()
{
    if (!is_admin()) {
        header("Location: login.php");
        exit();
    }
}

// ---- availability ----
// $book is a row from the book_status view.
//   a reservation exists + a copy is on the shelf  -> it is being held for that patron
//   a reservation exists + no copy on the shelf    -> checked out, and next in line is taken
//   no reservation + a copy on the shelf           -> available
//   no reservation + no copy on the shelf          -> checked out (this is the one a patron can reserve)
function book_status($book)
{
    if ($book["reserved_by"] !== null) {
        return $book["copies_available"] > 0 ? "Reserved (waiting for pickup)" : "Checked out and reserved";
    }
    return $book["copies_available"] > 0 ? "Available" : "Checked out";
}

// ---- page layout ----
function page_header($title)
{
    $user = me();
    echo "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n";
    echo "<title>" . h($title) . " - Library</title>\n";
    echo "<link rel=\"stylesheet\" href=\"style.css\">\n</head>\n<body>\n<nav>\n";
    echo "<b>Library</b> <a href=\"index.php\">Search</a>";
    if ($user) {
        echo " <a href=\"my.php\">My items</a>";
        if (is_admin()) {
            echo " <a href=\"admin.php\">Admin desk</a>";
        }
        echo " <span>Signed in as " . h($user["username"]) . " (" . h($user["role"]) . ")</span>";
        echo " <a href=\"logout.php\">Log out</a>";
    } else {
        echo " <a href=\"login.php\">Log in</a> <a href=\"register.php\">Create account</a>";
    }
    echo "\n</nav>\n<h1>" . h($title) . "</h1>\n";
}

// the red error line and green success line shown above a page's content
function show_messages($error, $message)
{
    if ($error) {
        echo "<p class=\"error\">" . h($error) . "</p>\n";
    }
    if ($message) {
        echo "<p class=\"success\">" . h($message) . "</p>\n";
    }
}

function page_footer()
{
    echo "</body>\n</html>\n";
}
