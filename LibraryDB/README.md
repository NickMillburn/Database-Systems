# Library Database

A MySQL library database built from the ER diagram, with a PHP web interface.
Patrons create an account, search for items, and reserve items that are checked
out. Admins check items in and out and remove reservations. Runs on the Jetson's
LAMP server next to the earlier projects.

## Setup on the Jetson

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

## Running it on another computer

The project needs two programs: **PHP** (7.4 or newer, with the mysqli
extension) and **MySQL or MariaDB**. The steps are the same four everywhere:

1. create the `jetson` / `orin` database login the pages use
2. load `sql/schema.sql` (creates the database)
3. run `seed.php` (fills in the fake data)
4. serve the `web/` folder

Run every command below from inside the `LibraryDB` folder. To reset the data
later, repeat steps 2 and 3.

### Linux (Ubuntu / Debian)

Install the LAMP pieces and create the login, then use the same installer as
the Jetson:

```
sudo apt install apache2 mysql-server php libapache2-mod-php php-mysql
sudo mysql -e "CREATE USER IF NOT EXISTS 'jetson'@'localhost' IDENTIFIED BY 'orin';"
sudo bash install.sh
```

Open `http://localhost/library/`.

### Windows

Install [XAMPP](https://www.apachefriends.org/), open the XAMPP Control Panel
and press Start next to MySQL. Then in PowerShell:

```
C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE USER IF NOT EXISTS 'jetson'@'localhost' IDENTIFIED BY 'orin'; GRANT ALL PRIVILEGES ON library.* TO 'jetson'@'localhost';"
C:\xampp\mysql\bin\mysql.exe -u root -e "source sql/schema.sql"
C:\xampp\php\php.exe seed.php
C:\xampp\php\php.exe -S localhost:8000 -t web
```

Open `http://localhost:8000/`. The last command is PHP's built-in web server;
leave the window open while using the site and press Ctrl+C to stop it.

### Mac

Install [Homebrew](https://brew.sh/), then in Terminal:

```
brew install php mysql
brew services start mysql
mysql -u root -e "CREATE USER IF NOT EXISTS 'jetson'@'localhost' IDENTIFIED BY 'orin'; GRANT ALL PRIVILEGES ON library.* TO 'jetson'@'localhost';"
mysql -u root -e "source sql/schema.sql"
php seed.php
php -S localhost:8000 -t web
```

Open `http://localhost:8000/`. Press Ctrl+C to stop the server.

### If something goes wrong

| Message | Cause |
|---|---|
| `Access denied for user 'root'` | Your MySQL root account has a password. Add `-p` after `-u root` and type it when asked |
| `Database connection failed: Access denied for user 'jetson'` | Step 1 (creating the login) did not run |
| `Database connection failed: Unknown database 'library'` | Step 2 (loading `schema.sql`) did not run |
| `Class "mysqli" not found` | PHP's mysqli extension is off. On Linux, `sudo apt install php-mysql` |

## Files

| Path | What it is |
|---|---|
| `sql/schema.sql` | Creates the `library` database: six tables and one view |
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
checkout_request(request_id, user_id -> user, book_id -> book, requested_date)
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

Three additions the assignment needed that the diagram does not have:

- `user.role` (patron or admin).
- `reservation`. Its primary key is `book_id`, so the database itself allows
  only one reservation per book.
- `checkout_request`. A patron asks for an item that is on the shelf; the admin
  desk lists the requests. `UNIQUE (user_id, book_id)` stops duplicate requests.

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
| A patron asks for an on-shelf item; the admin checks it out or removes the request | `index.php` adds a `checkout_request` row; `admin.php` lists them. Checking out deletes the request in the same transaction |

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
5. **Check out requests.** Sapiens was requested by dave. Press *Check out to dave*, or Remove request.
   To show it from the start: as a patron, press Request check out on any available item, then look at the admin desk.

phpMyAdmin: log in as `jetson` / `orin`, open the `library` database. The
Designer tab shows the foreign keys. `book_status` is listed under Views.

## Not built

- Paying a fine from the web pages (`paid_date` can be set in phpMyAdmin).
- Adding or editing books from the web pages.
- A waiting list. One reservation per item, as the assignment asks.

## What was and was not tested

- Tested: the Jetson install, and the search, reserve, check-out and check-in pages.
- Not tested: the check out request feature, and the Windows, Mac and other-Linux
  setup steps above. Those were written from how XAMPP, Homebrew and apt normally work.
