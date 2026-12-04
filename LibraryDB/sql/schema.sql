-- ============================================================================
-- schema.sql
--
-- WHAT THIS FILE DOES
-- Creates the library database: six tables and one view.
-- Run it with:  sudo mysql < sql/schema.sql   (install.sh does this)
-- Running it DROPS and recreates everything, so it also works as a reset.
--
-- HOW THE ER DIAGRAM BECAME TABLES
--   BOOK, USER and FINE are entities, so each became a table.
--   CHECKS OUT (USER M : N BOOK) is many-to-many, so it became its own table,
--     checkout, holding the diamond's attributes (checkout_date, due_date,
--     return_date) and a foreign key to each side.
--   INCURS (USER 1 : N FINE) became a foreign key on the "many" side:
--     fine.user_id. It is NOT NULL because every fine must belong to a user
--     (the double line in the diagram).
--   copies_available is the dashed (derived) attribute. It is not a column.
--     The book_status view at the bottom computes it.
--
-- THREE THINGS ADDED FOR THE ASSIGNMENT (not in the diagram)
--   user.role      patron or admin. Only admins check books in and out.
--   reservation    RESERVES (USER 1 : N BOOK): a patron's hold on a book.
--                  book_id is the primary key, so the database itself
--                  guarantees a book can have only one reservation at a time.
--   checkout_request  REQUESTS (USER M : N BOOK): a patron asking the admin to
--                  check out a book that is on the shelf. The admin desk lists
--                  the requests and checks each one out or removes it.
-- ============================================================================

CREATE DATABASE IF NOT EXISTS library;
USE library;

-- children first so the foreign keys do not block the drops
DROP VIEW IF EXISTS book_status;
DROP TABLE IF EXISTS fine;
DROP TABLE IF EXISTS checkout_request;
DROP TABLE IF EXISTS reservation;
DROP TABLE IF EXISTS checkout;
DROP TABLE IF EXISTS book;
DROP TABLE IF EXISTS user;

-- One title in one format. The same title as a Book and as a Tape is two rows.
CREATE TABLE book (
    book_id      INT AUTO_INCREMENT PRIMARY KEY,
    title        VARCHAR(150) NOT NULL,
    author       VARCHAR(100) NOT NULL,      -- for a Tape this is still the author, not the narrator
    isbn         VARCHAR(20),                -- not unique: publishers reuse ISBNs
    format       ENUM('Book', 'eBook', 'Tape') NOT NULL,
    genre        VARCHAR(40),
    pub_year     INT,
    copies_owned INT NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- A person with a login. role decides what the web pages let them do.
CREATE TABLE user (
    user_id       INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(30) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,     -- made by PHP's password_hash(), never the real password
    name          VARCHAR(80) NOT NULL,
    email         VARCHAR(100) NOT NULL,
    phone         VARCHAR(20),
    role          ENUM('patron', 'admin') NOT NULL DEFAULT 'patron'
) ENGINE=InnoDB;

-- CHECKS OUT: one row each time a user takes a book home.
-- It has its own id because the same user can check out the same book again later.
-- return_date is NULL while the book is still out. Checking it in fills the date in.
CREATE TABLE checkout (
    checkout_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL,
    book_id       INT NOT NULL,
    checkout_date DATE NOT NULL,
    due_date      DATE NOT NULL,
    return_date   DATE NULL,
    FOREIGN KEY (user_id) REFERENCES user(user_id),
    FOREIGN KEY (book_id) REFERENCES book(book_id)
) ENGINE=InnoDB;

-- RESERVES: a patron's hold on a book. The row is deleted when the hold is
-- removed or when the book is checked out to that patron.
-- book_id is the primary key = at most one reservation per book.
CREATE TABLE reservation (
    book_id       INT PRIMARY KEY,
    user_id       INT NOT NULL,
    reserved_date DATE NOT NULL,
    FOREIGN KEY (book_id) REFERENCES book(book_id),
    FOREIGN KEY (user_id) REFERENCES user(user_id)
) ENGINE=InnoDB;

-- REQUESTS: a patron asking to check out a book that is on the shelf.
-- A patron cannot check a book out themselves, so this is how they ask.
-- The row is deleted when the admin checks the book out to them, when the admin
-- removes the request, or when the patron cancels it.
-- UNIQUE (user_id, book_id) = a patron can ask for the same book only once.
CREATE TABLE checkout_request (
    request_id     INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT NOT NULL,
    book_id        INT NOT NULL,
    requested_date DATE NOT NULL,
    UNIQUE (user_id, book_id),
    FOREIGN KEY (user_id) REFERENCES user(user_id),
    FOREIGN KEY (book_id) REFERENCES book(book_id)
) ENGINE=InnoDB;

-- INCURS: money a user owes. paid_date stays NULL until the fine is paid.
CREATE TABLE fine (
    fine_id     INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    amount      DECIMAL(6,2) NOT NULL,
    reason      ENUM('overdue', 'lost', 'damaged') NOT NULL,
    issued_date DATE NOT NULL,
    paid_date   DATE NULL,
    FOREIGN KEY (user_id) REFERENCES user(user_id)
) ENGINE=InnoDB;

-- The derived attribute. A view is a saved query that can be read like a table.
--   copies_available = copies_owned minus the checkouts with no return date
--   next_due         = the soonest due date among the copies that are out
--   reserved_by      = the user holding the reservation, or NULL
-- The web pages read book availability from here, so the rule lives in one place.
CREATE VIEW book_status AS
SELECT b.book_id, b.title, b.author, b.isbn, b.format, b.genre, b.pub_year, b.copies_owned,
       b.copies_owned - (SELECT COUNT(*) FROM checkout c
                         WHERE c.book_id = b.book_id AND c.return_date IS NULL) AS copies_available,
       (SELECT MIN(c.due_date) FROM checkout c
        WHERE c.book_id = b.book_id AND c.return_date IS NULL) AS next_due,
       r.user_id AS reserved_by
FROM book b
LEFT JOIN reservation r ON r.book_id = b.book_id;
