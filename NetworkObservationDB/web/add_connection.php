<?php
/*
 * add_connection.php  (the ADD interface: log one connection by hand)
 *
 * WHAT THIS FILE DOES
 * Shows a form for entering one connection, and when the form is submitted,
 * inserts one row into the connection table.
 *
 * WHY IT COUNTS AS NON-TRIVIAL
 * The form only asks for what a raw log line would contain (which interface,
 * IPs, ports, bytes). A connection row also has three foreign keys, and the
 * user does not type those. The page looks them up in the other tables first:
 *   step 1  interface + device   which device the chosen MAC address belongs to
 *   step 2  connection           the interface's latest local IP, if left blank
 *   step 3  service              the service that was hit (the TARGETS relationship),
 *                                matched on device + port + protocol
 *   step 4  organization         who owns the remote IP (the BELONGS TO relationship),
 *                                taken from earlier connections to the same address
 *   step 5  INSERT into connection with those links filled in
 * Steps 3 to 5 live in connection_lib.php, because the capture agents (ingest.php)
 * store their connections through exactly the same functions.
 * This is the same shape as the bicycle reservation example in the assignment:
 * check the other tables, then insert a row that links to existing rows.
 *
 * HOW ONE FILE IS BOTH THE FORM AND THE HANDLER
 * The form posts back to this same file. A normal visit is a GET request, so the
 * big if-block in section 3 is skipped and only the empty form is printed. Pressing
 * Save sends a POST request, so the if-block runs first and then the form is
 * printed again with a success or error message above it.
 */

require_once __DIR__ . "/connection_lib.php";

// ---- Section 1: dropdown contents ----
// dropdown of my interfaces: MAC address => "device / type (MAC)". Joins interface to device.
$interfaces = [];
// Lists every interface with the name of the device it belongs to.
foreach (rows(
    "SELECT i.mac_address, d.name, i.if_type
     FROM interface i JOIN device d ON d.device_id = i.device_id
     ORDER BY d.name, i.if_type"
) as $i) {
    $interfaces[$i["mac_address"]] = $i["name"] . " / " . $i["if_type"] . " (" . $i["mac_address"] . ")";
}
// dropdown of organizations. The empty value means let step 4 work it out.
$orgs = ["" => "auto (look up by remote IP)"];
// Lists the organizations by name.
foreach (rows("SELECT org_id, org_name FROM organization ORDER BY org_name") as $o) {
    $orgs[$o["org_id"]] = $o["org_name"];
}

// ---- Section 2: variables for this request ----
$error = "";
$saved = [];   // lines describing what was saved and what it got linked to
$ran = [];     // the SQL a submitted form ran: the lookups, then the INSERT
$f = [         // form values, kept so the form refills after a submit
    "mac" => "", "direction" => "inbound", "access_path" => "cloudflare_tunnel", "protocol" => "tcp",
    "local_ip" => "", "local_port" => "", "remote_ip" => "", "remote_port" => "",
    "org_id" => "", "bytes_sent" => "0", "bytes_received" => "0", "seconds" => "60",
];

// ---- Section 3: handle a submitted form ----
// Only runs when Save was pressed. A plain page visit skips all of this.
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $mark = sql_mark();
    // copy what the user typed over the defaults. trim() removes stray spaces.
    foreach ($f as $key => $default) {
        $f[$key] = trim($_POST[$key] ?? $default);
    }
    // numbers are forced to integers. max(0, ...) stops negative byte counts.
    $seconds = max(0, (int) $f["seconds"]);
    // the connection ended now and started $seconds ago, both in UTC
    $c = [
        "mac" => $f["mac"], "direction" => $f["direction"], "access_path" => $f["access_path"],
        "protocol" => $f["protocol"], "local_ip" => $f["local_ip"], "local_port" => (int) $f["local_port"],
        "remote_ip" => $f["remote_ip"], "remote_port" => (int) $f["remote_port"], "org_id" => $f["org_id"],
        "bytes_sent" => max(0, (int) $f["bytes_sent"]), "bytes_received" => max(0, (int) $f["bytes_received"]),
        "started_at" => gmdate("Y-m-d H:i:s", time() - $seconds), "ended_at" => gmdate("Y-m-d H:i:s"),
    ];

    // step 1: the interface must exist; it tells us the device
    $device = interface_device($c["mac"]);

    // step 2: no local IP typed in -> use the last one this interface was seen with
    if ($device && $c["local_ip"] === "") {
        // Finds the local IP on this interface's most recent connection.
        $last = rows(
            "SELECT local_ip FROM connection WHERE mac_address = ? ORDER BY started_at DESC LIMIT 1",
            "s",
            [$c["mac"]]
        );
        $c["local_ip"] = $last ? $last[0]["local_ip"] : "";
    }

    // validation: the first check that fails sets $error. Only when every check
    // passes does the final else run and save anything.
    if (!$device) {
        $error = "Pick an interface.";
    } elseif (isset(ALLOWED_PATHS[$c["direction"]]) && $c["local_ip"] === "") {
        $error = "This interface has no earlier connections to copy a local IP from, so type one in.";
    } elseif (($error = check_connection($c)) === "") {
        $saved[] = "Interface " . $c["mac"] . " belongs to " . $device["name"] . ".";
        // steps 3 and 4: find the service that was hit and who owns the remote address
        $links = link_connection($c, (int) $device["device_id"]);
        $saved = array_merge($saved, $links["notes"]);
        // step 5: insert
        try {
            $id = insert_connection($c, $links, "manual");
            array_unshift($saved, "Saved connection #$id.");
        } catch (mysqli_sql_exception $e) {
            $saved = [];
            $error = "Insert failed: " . $e->getMessage();
        }
    }
    $ran = sql_since($mark);
}

// ---- Section 4: output ----
// The third argument is the note shown under the title.
page_header(
    "Log a connection",
    0,
    "This is my add interface. It adds one row to the connection table. It is non-trivial "
    . "because I only type what a raw log line would have. The page looks up the device, the "
    . "service and the organization in the other tables to fill in the three foreign keys "
    . "before it inserts."
);
?>
<p class="hint">
    Example: pick jellyfin / ethernet, inbound, cloudflare_tunnel, tcp, local port 8096,
    remote 104.16.132.229 port 51000. The page links it to the Jellyfin service and to Cloudflare on its own.
    Change the local port to 23 and it is saved with no service, which makes it show up in report 7.
</p>

<?php /* Message area: a red box for an error, or a green box listing what was saved and linked. */ ?>
<?php if ($error): ?>
    <p class="error"><?php echo h($error); ?></p>
<?php endif; ?>
<?php if ($saved): ?>
    <div class="ok">
        <?php foreach ($saved as $line): ?>
            <?php echo h($line); ?><br>
        <?php endforeach; ?>
        <a href="connections.php?days=1&amp;remote_ip=<?php echo urlencode($f["remote_ip"]); ?>">See it in the connection log</a>
    </div>
<?php endif; ?>

<?php show_sql($ran, "Show the SQL this ran (the lookups in the other tables, then the INSERT)"); ?>

<?php /* The form. method="post" because it changes data. Each input's name="..." is the
   key it arrives under in $_POST. value=... refills what the user typed, so a
   failed validation does not wipe the form. */ ?>
<form class="grid panel" method="post" action="add_connection.php">
    <label>My interface
        <select name="mac" required><?php echo options(["" => "choose..."] + $interfaces, $f["mac"]); ?></select>
    </label>
    <label>Direction
        <select name="direction"><?php echo options(["inbound" => "inbound (outside reached me)",
            "outbound" => "outbound (I reached outside)", "internal" => "internal (both ends mine)"], $f["direction"]); ?></select>
    </label>
    <label>Access path
        <select name="access_path"><?php echo options(["lan" => "lan", "internet" => "internet", "tailscale" => "tailscale",
            "cloudflare_tunnel" => "cloudflare_tunnel", "port_forward" => "port_forward"], $f["access_path"]); ?></select>
    </label>
    <label>Protocol
        <select name="protocol"><?php echo options(["tcp" => "tcp", "udp" => "udp"], $f["protocol"]); ?></select>
    </label>
    <label>Local IP (blank = interface's latest)
        <input type="text" name="local_ip" value="<?php echo h($f["local_ip"]); ?>">
    </label>
    <label>Local port
        <input type="number" name="local_port" min="1" max="65535" required value="<?php echo h($f["local_port"]); ?>">
    </label>
    <label>Remote IP
        <input type="text" name="remote_ip" required value="<?php echo h($f["remote_ip"]); ?>">
    </label>
    <label>Remote port
        <input type="number" name="remote_port" min="1" max="65535" required value="<?php echo h($f["remote_port"]); ?>">
    </label>
    <label>Organization
        <select name="org_id"><?php echo options($orgs, $f["org_id"]); ?></select>
    </label>
    <label>Bytes sent
        <input type="number" name="bytes_sent" min="0" value="<?php echo h($f["bytes_sent"]); ?>">
    </label>
    <label>Bytes received
        <input type="number" name="bytes_received" min="0" value="<?php echo h($f["bytes_received"]); ?>">
    </label>
    <label>Lasted (seconds, ending now)
        <input type="number" name="seconds" min="0" value="<?php echo h($f["seconds"]); ?>">
    </label>
    <button type="submit">Save connection</button>
</form>
<?php
page_footer();
