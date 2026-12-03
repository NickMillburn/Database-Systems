# Library Database

A MySQL library database built from the ER diagram, with a PHP web interface.
Patrons create an account, search for items, and reserve items that are checked
out. Admins check items in and out and remove reservations. Runs on the Jetson's
LAMP server next to the earlier projects.

## Setup

On the Jetson, after `git pull`:

```
sudo bash LibraryDB/install.sh
```

Then open `http://<jetson address>/library/`. Running the command again resets
the database to the starting data.

Logins made by the seed data:

| Username | Password | Role |
|---|---|---|
| admin | admin123 | admin |
| alice, bob, carol, dave | password | patron |

## Files

| Path | What it is |
|---|---|
| `sql/schema.sql` | Creates the `library` database: five tables and one view |
| `seed.php` | Fills in the fake data (PHP so it can hash the passwords) |
| `install.sh` | Loads both and copies `web/` to `/var/www/html/library/` |
| `web/db.php` | Shared functions: connection, `rows()`, `run()`, login session, page header |
| `web/index.php` | Search and availability. Patrons reserve / remove a reservation here |
| `web/my.php` | A user's checked-out items with due dates, reservations, fines, contact info |
| `web/admin.php` | Admin only: check out, check in, remove reservations |
| `web/register.php`, `login.php`, `logout.php` | Accounts |

## Schema

```
book(book_id, title, author, isbn, format, genre, pub_year, copies_owned)
user(user_id, username, password_hash, name, email, phone, role)
checkout(checkout_id, user_id -> user, book_id -> book, checkout_date, due_date, return_date)
reservation(book_id -> book, user_id -> user, reserved_date)
fine(fine_id, user_id -> user, amount, reason, issued_date, paid_date)
book_status   (view: every book column + copies_available, next_due, reserved_by)
```

How the ER diagram became this:

- **BOOK, USER, FINE** are entities, so each is a table.
- **CHECKS OUT** (M:N) is its own table, `checkout`, with the diamond's three
  dates. `return_date` is NULL while the item is out.
- **INCURS** (1:N, total) is the NOT NULL foreign key `fine.user_id`.
- **copies_available** (derived, dashed) is not stored. The `book_status` view
  computes it as `copies_owned` minus the checkouts with no return date.

Two additions the assignment needed that the diagram does not have:

- `user.role` (patron or admin).
- `reservation`. Its primary key is `book_id`, so the database itself allows
  only one reservation per book.

## The rules, and where they are enforced

| Rule | Where |
|---|---|
| Status of an item | `book_status()` in `db.php`, from the view's `copies_available` and `reserved_by` |
| A patron can reserve only when no copy is on the shelf | `index.php`, checked before the INSERT |
| An item can have only one reservation | `index.php` check, and the primary key on `reservation` |
| A patron can remove only their own reservation | `DELETE ... WHERE book_id = ? AND user_id = ?` |
| Only an admin checks in / out or removes others' reservations | `require_admin()` at the top of `admin.php` |
| A reserved item can only be checked out to the patron who reserved it | `admin.php`, check_out |
| Checking out to the reserver removes the reservation | `admin.php`, one transaction (INSERT + DELETE) |
| Checking in late adds an overdue fine ($0.25 a day) | `admin.php`, one transaction (UPDATE + INSERT) |

## Demo walkthrough

Patron (log in as `alice` / `password`):

1. **Search.** Search for "hobbit". The Book shows *Checked out* with a due date; the eBook shows *Available*.
2. **Place a hold.** Press Reserve on The Hobbit (Book). Its status becomes *Checked out and reserved*.
   Available items such as Pride and Prejudice have no Reserve button.
3. **My items.** Shows Dune and The Shining checked out with due dates, and
   reservations on 1984 and The Hobbit.
4. **Remove a hold.** Press Remove reservation on The Hobbit.
5. Log in as `carol` and look at 1984: it is reserved by alice, so there is no Reserve button.
6. Create a new account on the Create account page to show registration.

Admin (log in as `admin` / `admin123`):

1. **Check out.** Pick Pride and Prejudice and a patron, press Check out.
2. **Check out to the reserver.** The Martian is on the shelf waiting for bob. Press *Check out to bob*.
   The reservation disappears and it shows under Checked out now.
3. **Check in.** Check in 1984 (carol, overdue). A fine is added for carol, and
   1984 is now waiting for alice, with a *Check out to alice* button.
4. **Remove a reservation.** Press Remove reservation on any row.

phpMyAdmin: log in as `jetson` / `orin`, open the `library` database. The
Designer tab shows the foreign keys. `book_status` is listed under Views.

## Not built

- Paying a fine from the web pages (`paid_date` can be set in phpMyAdmin).
- Adding or editing books from the web pages.
- A waiting list. One reservation per item, as the assignment asks.

## Not tested

Written on a machine with no PHP or MySQL, so none of this has been run yet.
