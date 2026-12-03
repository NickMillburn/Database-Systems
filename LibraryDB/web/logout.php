<?php
// logout.php: forget the signed-in user and go back to the search page.
require_once __DIR__ . "/db.php";
$_SESSION = [];
session_destroy();
header("Location: index.php");
exit();
