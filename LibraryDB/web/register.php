<?php
/*
 * register.php  (create an account)
 *
 * WHAT THIS FILE DOES
 * Shows the sign-up form. On submit it checks the fields, hashes the password,
 * and inserts one row into the user table. New accounts are always patrons.
 * The username column is UNIQUE, so the database rejects a taken username.
 */
require_once __DIR__ . "/db.php";

$error = "";
$f = ["username" => "", "name" => "", "email" => "", "phone" => ""];

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    foreach ($f as $key => $unused) {
        $f[$key] = trim($_POST[$key] ?? "");
    }
    $password = $_POST["password"] ?? "";

    if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $f["username"])) {
        $error = "Username must be 3 to 30 letters, numbers or underscores.";
    } elseif (strlen($password) < 6) {
        $error = "Password must be at least 6 characters.";
    } elseif ($f["name"] === "") {
        $error = "Name is required.";
    } elseif (!filter_var($f["email"], FILTER_VALIDATE_EMAIL)) {
        $error = "Enter a valid email address.";
    } else {
        try {
            // password_hash() salts and hashes the password. Only the hash is stored.
            run(
                "INSERT INTO user (username, password_hash, name, email, phone, role)
                 VALUES (?, ?, ?, ?, NULLIF(?, ''), 'patron')",
                "sssss",
                [$f["username"], password_hash($password, PASSWORD_DEFAULT), $f["name"], $f["email"], $f["phone"]]
            );
            // sign the new patron in and send them to the search page
            sign_in(["user_id" => db()->insert_id, "username" => $f["username"],
                     "name" => $f["name"], "role" => "patron"]);
            header("Location: index.php");
            exit();
        } catch (mysqli_sql_exception $e) {
            $error = "That username is already taken.";
        }
    }
}

page_header("Create account");
show_messages($error, "");
?>
<form class="stacked" method="post" action="register.php">
    <label>Username
        <input type="text" name="username" maxlength="30" required value="<?php echo h($f["username"]); ?>">
    </label>
    <label>Password (at least 6 characters)
        <input type="password" name="password" required>
    </label>
    <label>Full name
        <input type="text" name="name" maxlength="80" required value="<?php echo h($f["name"]); ?>">
    </label>
    <label>Email
        <input type="email" name="email" maxlength="100" required value="<?php echo h($f["email"]); ?>">
    </label>
    <label>Phone (optional)
        <input type="text" name="phone" maxlength="20" value="<?php echo h($f["phone"]); ?>">
    </label>
    <br>
    <button type="submit">Create account</button>
</form>
<?php
page_footer();
