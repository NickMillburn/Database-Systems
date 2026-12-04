<?php
/*
 * seed.php
 *
 * WHAT THIS FILE DOES
 * Fills the library database with fake data. Run it after schema.sql:
 *     php seed.php          (install.sh does this)
 * It empties the tables first, so it can be run again to reset the demo.
 *
 * WHY IT IS PHP AND NOT A .sql FILE
 * The user table stores password hashes, and the hash has to be made by PHP's
 * password_hash() so that login.php's password_verify() accepts it.
 *
 * Dates are written relative to today (CURDATE() - INTERVAL n DAY) so the demo
 * always has something due soon and something overdue, whenever it is loaded.
 *
 * THE LOGINS IT CREATES
 *   admin / admin123                      (admin)
 *   alice, bob, carol, dave / password    (patrons)
 */
require_once __DIR__ . "/web/db.php";

// empty the tables, children first so the foreign keys allow it
foreach (["fine", "checkout_request", "reservation", "checkout", "book", "user"] as $table) {
    run("DELETE FROM $table");
}

// ---- users ----
$users = [
    // user_id, username, password, name, email, phone, role
    [1, "admin", "admin123", "Lee Librarian", "admin@library.example", "3195550100", "admin"],
    [2, "alice", "password", "Alice Nguyen",  "alice@example.com",     "3195550101", "patron"],
    [3, "bob",   "password", "Bob Martinez",  "bob@example.com",       "3195550102", "patron"],
    [4, "carol", "password", "Carol Smith",   "carol@example.com",     "3195550103", "patron"],
    [5, "dave",  "password", "Dave Johnson",  "dave@example.com",      null,         "patron"],
];
foreach ($users as $u) {
    run(
        "INSERT INTO user (user_id, username, password_hash, name, email, phone, role) VALUES (?, ?, ?, ?, ?, ?, ?)",
        "issssss",
        [$u[0], $u[1], password_hash($u[2], PASSWORD_DEFAULT), $u[3], $u[4], $u[5], $u[6]]
    );
}

// ---- books ----
// The same title in two formats is two rows (Dune is a Book, an eBook and a Tape).
run("INSERT INTO book (book_id, title, author, isbn, format, genre, pub_year, copies_owned) VALUES
    (1,  'Dune',                  'Frank Herbert',       '9780441172719', 'Book',  'Science Fiction', 1965, 2),
    (2,  'Dune',                  'Frank Herbert',       '9780441172719', 'eBook', 'Science Fiction', 1965, 1),
    (3,  'Dune',                  'Frank Herbert',       '9780143111580', 'Tape',  'Science Fiction', 1965, 1),
    (4,  'The Hobbit',            'J.R.R. Tolkien',      '9780547928227', 'Book',  'Fantasy',         1937, 1),
    (5,  'The Hobbit',            'J.R.R. Tolkien',      '9780547928227', 'eBook', 'Fantasy',         1937, 1),
    (6,  '1984',                  'George Orwell',       '9780451524935', 'Book',  'Dystopian',       1949, 1),
    (7,  'Pride and Prejudice',   'Jane Austen',         '9780141439518', 'Book',  'Romance',         1813, 2),
    (8,  'To Kill a Mockingbird', 'Harper Lee',          '9780061120084', 'Book',  'Fiction',         1960, 1),
    (9,  'The Great Gatsby',      'F. Scott Fitzgerald', '9780743273565', 'Book',  'Fiction',         1925, 1),
    (10, 'The Martian',           'Andy Weir',           '9780553418026', 'Book',  'Science Fiction', 2014, 1),
    (11, 'The Martian',           'Andy Weir',           '9780553418026', 'Tape',  'Science Fiction', 2014, 1),
    (12, 'Educated',              'Tara Westover',       '9780399590504', 'Book',  'Memoir',          2018, 1),
    (13, 'Sapiens',               'Yuval Noah Harari',   '9780062316097', 'Book',  'History',         2011, 2),
    (14, 'Becoming',              'Michelle Obama',      '9781524763138', 'Tape',  'Memoir',          2018, 1),
    (15, 'The Shining',           'Stephen King',        '9780307743657', 'Book',  'Horror',          1977, 1),
    (16, 'Gone Girl',             'Gillian Flynn',       '9780307588371', 'eBook', 'Thriller',        2012, 1)");

// ---- checkouts ----
// The last column is return_date. NULL means the book is still out.
run("INSERT INTO checkout (user_id, book_id, checkout_date, due_date, return_date) VALUES
    (2, 1,  CURDATE() - INTERVAL 4 DAY,  CURDATE() + INTERVAL 10 DAY, NULL),
    (2, 15, CURDATE() - INTERVAL 4 DAY,  CURDATE() + INTERVAL 10 DAY, NULL),
    (3, 4,  CURDATE() - INTERVAL 9 DAY,  CURDATE() + INTERVAL 5 DAY,  NULL),
    (4, 6,  CURDATE() - INTERVAL 17 DAY, CURDATE() - INTERVAL 3 DAY,  NULL),
    (5, 16, CURDATE() - INTERVAL 3 DAY,  CURDATE() + INTERVAL 11 DAY, NULL),
    (5, 10, CURDATE() - INTERVAL 16 DAY, CURDATE() - INTERVAL 2 DAY,  CURDATE() - INTERVAL 2 DAY),
    (3, 9,  CURDATE() - INTERVAL 30 DAY, CURDATE() - INTERVAL 16 DAY, CURDATE() - INTERVAL 12 DAY),
    (4, 13, CURDATE() - INTERVAL 40 DAY, CURDATE() - INTERVAL 26 DAY, CURDATE() - INTERVAL 28 DAY)");

// ---- reservations ----
// 1984 (book 6) is still out with carol and overdue; alice is waiting for it.
// The Martian (book 10) came back from dave; it is on the shelf held for bob.
run("INSERT INTO reservation (book_id, user_id, reserved_date) VALUES
    (6,  2, CURDATE() - INTERVAL 2 DAY),
    (10, 3, CURDATE() - INTERVAL 1 DAY)");

// ---- check out requests ----
// dave has asked for Sapiens (book 13), which is on the shelf. It shows on the admin desk.
run("INSERT INTO checkout_request (user_id, book_id, requested_date) VALUES
    (5, 13, CURDATE())");

// ---- fines ----
// bob returned The Great Gatsby 4 days late and has paid. carol's fine is unpaid.
run("INSERT INTO fine (user_id, amount, reason, issued_date, paid_date) VALUES
    (3, 1.00, 'overdue', CURDATE() - INTERVAL 12 DAY, CURDATE() - INTERVAL 10 DAY),
    (4, 5.00, 'damaged', CURDATE() - INTERVAL 28 DAY, NULL)");

echo "Seeded: 5 users, 16 books, 8 checkouts, 2 reservations, 1 request, 2 fines.\n";
echo "Logins: admin / admin123, and alice, bob, carol, dave / password\n";
