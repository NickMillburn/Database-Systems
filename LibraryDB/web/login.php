<?php
/*
 * login.php
 *
 * WHAT THIS FILE DOES
 * Looks the username up in the user table and checks the typed password against
 * the stored hash with password_verify(). On success the user is saved in the
 * session. Admins land on the admin desk, patrons on their items page.
 */
require_once __DIR__ . "/db.php";

$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $found = rows("SELECT * FROM user WHERE username = ?", "s", [trim($_POST["username"] ?? "")]);
    if ($found && password_verify($_POST["password"] ?? "", $found[0]["password_hash"])) {
        sign_in($found[0]);
        header("Location: " . (is_admin() ? "admin.php" : "my.php"));
        exit();
    }
    // the same message for both cases, so it does not reveal which usernames exist
    $error = "Wrong username or password.";
}

page_header("Log in");
show_messages($error, "");
?>
<form class="stacked" method="post" action="login.php">
    <label>Username
        <input type="text" name="username" required>
    </label>
    <label>Password
        <input type="password" name="password" required>
    </label>
    <br>
    <button type="submit">Log in</button>
</form>
<p class="hint">No account yet? <a href="register.php">Create one</a>.</p>
<?php
page_footer();
