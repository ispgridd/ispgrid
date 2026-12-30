# Setting up ISPGrid and your NAS

This guide takes you from a fresh install to your first customer online, in the order you do the work. Each step
says where a value comes from at the moment you need it, so nothing has to be remembered from an earlier section.
Follow the sections in order.

> [!NOTE]
> **NAS = your MikroTik router.** ISPGrid calls the MikroTik that your customers connect through a **NAS**
> (Network Access Server), in the panel and in this guide. If you have several MikroTiks, each one is a NAS.
> PPPoE also works with an [accel-ppp](#10-accel-ppp-pppoe) or [VyOS](#11-vyos-pppoe) NAS: sections 1 to 9 are
> for MikroTik, and sections 10 and 11 cover those two.
> When this guide says **customer's router**, it means the customer's own device in their home or office.

**Before you start**

- ISPGrid is installed, and you can log in to the panel.
- You can open a terminal on the NAS: in Winbox, click **New Terminal**.
- Keep the panel and Winbox open side by side: most steps use both.
- The commands are for RouterOS 7. Where RouterOS 6 needs something different, the guide says so.

**About the commands:** each command block is followed by a **Change** line that lists the values you must replace
with your own. Everything else can be pasted as it is. The examples in this guide use these values:

| What | Example used in this guide |
|---|---|
| The ISPGrid server, as the NAS reaches it | `10.250.0.1` (the WireGuard tunnel) |
| The NAS, as the server sees it | `10.250.0.2` (its tunnel address) |
| The NAS's internet port | `ether1` |
| The port or bridge your PPPoE customers are on | `bridge1` |
| The port your IPoE customers are on | `ether10` |
| The NAS's own address for PPPoE | `10.255.255.1` |
| Pool for PPPoE customers | `pppoe`: `10.50.1.2` to `10.50.1.254` |
| Pool for expired and disabled customers | `disabled_pool`: `10.0.0.2` to `10.0.7.254` |
| Network for IPoE customers | `10.60.1.0/24`, gateway `10.60.1.1` |

Pick your own networks so that none of them overlaps another, your office LAN, or the NAS's internet network.

**Contents**

1. [Connect the NAS to ISPGrid](#1-connect-the-nas-to-ispgrid)
2. [Set up PPPoE](#2-set-up-pppoe)
3. [Add a plan and a test customer](#3-add-a-plan-and-a-test-customer)
4. [Give customers internet (NAT)](#4-give-customers-internet-nat)
5. [Show expired customers a notice page](#5-show-expired-customers-a-notice-page)
6. [Set up IPoE](#6-set-up-ipoe)
7. [Set up Hotspot logins](#7-set-up-hotspot-logins)
8. [Protect the NAS](#8-protect-the-nas)
9. [Check that it works](#9-check-that-it-works)
10. [accel-ppp (PPPoE)](#10-accel-ppp-pppoe)
11. [VyOS (PPPoE)](#11-vyos-pppoe)
12. [If something does not work](#if-something-does-not-work)

## 1. Connect the NAS to ISPGrid

The NAS asks ISPGrid whether each customer may log in. Both sides need the same secret, so you add the NAS in the
panel and on the NAS in one go: the secret goes straight from one to the other.

### If you installed with WireGuard or L2TP

1. **On the ISPGrid server**, log in over SSH and run the script for your NAS. Use any name you like for the NAS:

   ```bash
   sudo /opt/ispgrid/deploy/wireguard/wg-add-peer.sh office-nas   # RouterOS 7
   sudo /opt/ispgrid/deploy/l2tp/l2tp-add-peer.sh office-nas      # RouterOS 6
   ```

   It prints the NAS's tunnel address (for example `10.250.0.2`) and a set of commands. Leave them on the
   screen: you paste them in step 3.
2. **In the panel**, go to **Network, NAS** and click **Add NAS**:
   - **IP address:** the tunnel address the script printed.
   - **Secret:** click **Generate a secret**, then click the eye icon and copy it.
   - **RouterOS version:** you find it on the NAS under **System, Resources**.

   Save.
3. **On the NAS**, take the commands from step 1, replace `THE-SECRET-OF-THIS-NAS-IN-ISPGRID` with the secret you
   just copied, and paste them into the NAS's terminal. They create the tunnel, point the NAS at ISPGrid and add a
   NAT rule for the notice page.

### If the NAS and the server are on the same LAN

1. **In the panel**, go to **Network, NAS** and click **Add NAS**: the **IP address** is the NAS's LAN address.
   Click **Generate a secret**, then the eye icon, and copy it. Save.
2. **On the NAS**, paste:

   ```
   /radius add address=SERVER-LAN-IP secret="THE-SECRET" service=ppp,hotspot timeout=3s comment="ISPGrid"
   /radius incoming set accept=yes
   ```

   **Change:** `SERVER-LAN-IP` to the ISPGrid server's LAN address, `THE-SECRET` to the secret you just copied.

### For every NAS

Turn on RADIUS for PPPoE:

```
/ppp aaa set use-radius=yes accounting=yes interim-update=5m
```

Three things to know:

- In **RADIUS** on the NAS, leave **Called ID**, **Domain** and **Realm** empty.
- Leave **Require Message Auth** at `yes for request resp` (the default on RouterOS 7.15 and later, and 6.49.18
  and later). On an older RouterOS, upgrade it. Until then, make sure the NAS has its real
  **RouterOS version** in the panel: ISPGrid then does not ask it for the Message-Authenticator. After the upgrade,
  change the version there too.
- Keep `interim-update` at 5 minutes or less. The panel treats a session it has not heard from for 15 minutes as
  closed.

**Lost the secret?** You never need to type it from memory: in the panel, **Network, NAS**, edit the NAS and click
the eye icon next to **Secret**.

**Check:** in Winbox, **RADIUS** lists the ISPGrid server.

## 2. Set up PPPoE

### Give the NAS its own address for PPPoE

Every PPPoE connection has two ends: the customer's address and the NAS's address. Give the NAS one address
of its own, used for all connections, on its loopback interface `lo`:

```
/ip address add address=10.255.255.1/32 interface=lo comment="ISPGrid: PPPoE gateway"
```

RouterOS 6 has no `lo`. Create an empty bridge and use that instead:

```
/interface bridge add name=loopback comment="ISPGrid: PPPoE gateway"
/ip address add address=10.255.255.1/32 interface=loopback
```

> [!CAUTION]
> Never use your upstream provider's gateway address here (the gateway of your default route). As soon as the
> first customer connects, the NAS takes that address as its own, and nobody can reach the internet any more,
> the NAS included.

### Create the pools, on the NAS and in the panel

ISPGrid tells the NAS which pool a customer gets by its name, so each pool exists twice with exactly the same
name: on the NAS (with its addresses) and in the panel.

1. **On the NAS:**

   ```
   /ip pool add name=pppoe ranges=10.50.1.2-10.50.1.254
   /ip pool add name=disabled_pool ranges=10.0.0.2-10.0.7.254
   ```

   **Change:** the address ranges to your own. Keep the names, or change them in the panel too.
2. **In the panel**, go to **Network, Pools** and add a pool named `pppoe`. Then go to **System, App settings** and
   choose it as **Pool for PPPoE customers**: every new PPPoE customer gets it.
3. **In the panel**, check **System, FreeRADIUS, Disabled pool**: it must say `disabled_pool`, the name on the
   NAS.

You do not need to add these networks under **IP, Addresses**: each connection gets its own route. They do need a
NAT rule (section 4), except the disabled pool.

### Set up the PPPoE profile

ISPGrid sends each customer's speed and pool (or static IP). The profile adds the rest: the NAS's address and
the DNS servers.

```
/ppp profile set default local-address=10.255.255.1 remote-address=pppoe dns-server=8.8.8.8,1.1.1.1 change-tcp-mss=yes
```

**Change:** `10.255.255.1` to the address you gave `lo` above, `dns-server` if you use other DNS servers.

Do not leave out `local-address` (logins then fail with "could not determine remote IP address") or `dns-server`
(customers then connect but cannot open websites).

### Start the PPPoE server

```
/interface pppoe-server server add service-name=ispgrid interface=bridge1 default-profile=default authentication=pap,chap,mschap1,mschap2 disabled=no
```

**Change:** `bridge1` to the port or bridge your customers are on.

You can also leave the service name empty (`service-name=""`): some customers' routers only connect to a server
without one.

### Static IPs for PPPoE customers (you can skip this for now)

To give some PPPoE customers a fixed address, go to **Network, IP ranges** in the panel and add a **PPPoE** range.
Every address of the range can be given to a customer, so a block like `203.0.113.0/29` gives you 8 static IPs. You
can also enter a first and last address, for example `10.70.0.100-10.70.0.200`.

- If some of your customers' routers do not accept addresses ending in `.0` or `.255`, tick **Leave out the
  first and last address**.
- A public block must be routed to your NAS by your upstream provider. A private block needs a NAT rule
  (section 4).

## 3. Add a plan and a test customer

1. **In the panel**, go to **Plans** and add a plan with its speed and validity. The slug fills itself in from the
   name.
2. Go to **Customers**, add a test customer with service type **PPPoE**, and **Recharge** them with the plan.
3. On a test customer's router (or a laptop with a PPPoE client), connect with that username and password.

Already have many plans and customers in a spreadsheet or another system? You can import them from CSV files under
**System, Import** instead of adding them one by one: [IMPORT.md](IMPORT.md) walks you through it.

**Check:** the customer shows up in **Online** in the panel. If not, the **Login log** says why.

## 4. Give customers internet (NAT)

Your customers use private addresses, so the NAS must translate them to its own public address on the way out.

First, mark your internet port. You only do this once:

```
/interface list add name=WAN
/interface list member add list=WAN interface=ether1
```

**Change:** `ether1` to your internet port.

Then add one rule for each network your customers use: the PPPoE pool, and each IP range for IPoE or static IPs.

```
/ip firewall nat add chain=srcnat src-address=10.50.1.0/24 out-interface-list=WAN action=masquerade comment="ISPGrid: PPPoE customers"
/ip firewall nat add chain=srcnat src-address=10.60.1.0/24 out-interface-list=WAN action=masquerade comment="ISPGrid: IPoE customers"
```

**Change:** the `src-address` networks to your own.

- **Do not add a rule for the disabled pool:** expired and disabled customers must not get internet. Section 5 also
  blocks it with filter rules, for when a wider NAT rule covers the pool.
- With a fixed public IP, you can use `action=src-nat to-addresses=YOUR-PUBLIC-IP` instead of `masquerade`.
- Check each network carefully: a rule for `10.5.1.0/24` does nothing for customers in `10.50.1.0/24`.

**Check:** a connected customer can ping `8.8.8.8` and open a website. In **IP, Firewall, NAT** the rule's packet
counter goes up.

## 5. Show expired customers a notice page

When a customer expires, or you set them to inactive or suspended, ISPGrid moves them to the disabled pool. With
these rules, any web page they open shows your notice page instead (served by ISPGrid on port 8088). Secure
`https://` sites cannot be redirected: they just fail to open.

First, block the internet for the disabled pool. Customers in it stay connected, so without these rules any NAT
rule that covers the pool (one for `10.0.0.0/8`, or one without a source address) would give them internet:

```
/ip firewall filter add chain=forward src-address=10.0.0.0/21 protocol=udp dst-port=53 action=accept comment="ISPGrid: DNS for disabled customers"
/ip firewall filter add chain=forward src-address=10.0.0.0/21 dst-address=10.250.0.1 protocol=tcp dst-port=8088 action=accept comment="ISPGrid: disabled customers to the notice page"
/ip firewall filter add chain=forward src-address=10.0.0.0/21 out-interface-list=WAN action=drop comment="ISPGrid: no internet for disabled customers"
```

**Change:** the same two values as in the notice page rules below.

- The first two let them look up website names and reach the notice page. The third blocks everything else to the
  internet.
- **The order counts.** If you already have rules in **IP, Firewall, Filter Rules** that accept forwarded traffic,
  move these three above them.

Then, in the panel, under **System, App settings**, fill in your ISP name, phone number and message for the
notice page. Then on the NAS:

```
/ip firewall nat add chain=dstnat src-address=10.0.0.0/21 protocol=tcp dst-port=80 action=dst-nat to-addresses=10.250.0.1 to-ports=8088 comment="ISPGrid: notice page"
/ip firewall nat add chain=srcnat src-address=10.0.0.0/21 protocol=udp dst-port=53 out-interface-list=WAN action=masquerade comment="ISPGrid: DNS for disabled customers"
```

**Change:** `10.250.0.1` to the ISPGrid server's address as the NAS reaches it: the `address=` of the `/radius`
entry from section 1 (in Winbox, **RADIUS**). `10.0.0.0/21` to your disabled pool's network (section 2).

- The first rule sends their web pages to the notice page.
- The second lets them look up website names (and nothing else), so their browser gets as far as the notice
  page.
- With a WireGuard or L2TP install, the commands from section 1 already added the rule that brings the notice page
  back to them. With a LAN install, add it yourself:

  ```
  /ip firewall nat add chain=srcnat dst-address=SERVER-LAN-IP protocol=tcp dst-port=8088 action=masquerade comment="ISPGrid: notice page replies"
  ```

  **Change:** `SERVER-LAN-IP` to the ISPGrid server's LAN address.

**Check:** set a test customer to **Inactive**. After they reconnect, a ping to `8.8.8.8` must fail, and opening
any `http://` website must show your notice page. If the ping works, look at the order of the filter rules again.

## 6. Set up IPoE

IPoE customers have no username and password on their router. You give their router a fixed IP address, and
ISPGrid recognizes them by that address. The first device that connects with it is tied to the customer; to
change the device later, use **Reset device** on the customer's page.

On the NAS, IPoE runs on a Hotspot that logs devices in by their MAC address. Put IPoE customers on a port
of their own, so your office LAN is not caught by it.

### Set up the port and the Hotspot

```
/ip address add address=10.60.1.1/24 interface=ether10 comment="ISPGrid: IPoE gateway"
/ip hotspot profile add name=ispgrid-ipoe hotspot-address=10.60.1.1 html-directory=hotspot-ipoe login-by=mac mac-auth-mode=mac-as-username-and-password use-radius=yes radius-accounting=yes radius-interim-update=5m
/ip hotspot add name=ipoe interface=ether10 profile=ispgrid-ipoe address-pool=none addresses-per-mac=unlimited idle-timeout=none disabled=no
/ip route add dst-address=10.0.0.0/21 gateway=ether10 comment="ISPGrid: disabled pool for IPoE"
/system scheduler add name=ispgrid-ipoe-retry interval=2m on-event="/ip hotspot host remove [find where server=\"ipoe\" and authorized=no]" comment="ISPGrid: let refused IPoE devices try again"
```

**Change:** `ether10` (in three places) to your IPoE port, `10.60.1.1/24` to your IPoE gateway and network,
`10.0.0.0/21` to your disabled pool's network.

What these do:

- The first three lines give the port its address and start the Hotspot on it.
- **The route** lets expired IPoE customers get answers back, including the notice page.
- **The scheduler** clears devices the Hotspot refused every 2 minutes, so they are asked again: after a recharge,
  a **Reset device**, or a corrected IP.

**IPoE customers on a VLAN instead of a port:** create the VLAN first, then use its name instead of `ether10` in
the commands above:

```
/interface vlan add name=vlan30-ipoe vlan-id=30 interface=bridge1
```

### Add the customer

1. In the panel, go to **Network, IP ranges** and add an **IPoE** range for this network: `10.60.1.0/24` with
   gateway `10.60.1.1`, the same as on the port above. Then in **System, App settings**, choose it as **IP range
   for IPoE customers**: each new IPoE customer gets the next free address.
2. Add a customer with service type **IPoE**. The panel gives them an IP address.
3. On the customer's router, set that IP address, with gateway `10.60.1.1` and your DNS servers.
4. Add a NAT rule for the IPoE network (section 4).

**Check:** the customer's router gets internet, and the customer shows up in **Online**.

### Show a message to devices with the wrong IP

A device whose IP is not given to any customer is refused, and the Hotspot then shows its own login page. Replace
that page with a message that asks the customer to call you:

1. In the panel, go to **System, App settings**. Fill in your ISP name and phone number under **Notice page** and
   save, then click **Download login.html**. The page asks the customer to call you, in the panel language.
2. In Winbox, open **Files**. After the Hotspot is set up there is a folder named `hotspot`. Copy it to a folder
   named `hotspot-ipoe` (the profile above uses that folder).
3. Drag the downloaded `login.html` onto the `hotspot-ipoe` folder, replacing the `login.html` that is there. Do
   this on every NAS with IPoE customers, and again after you change the ISP name or phone number.

In the panel, the **Login log** shows these devices as "Not an IPoE device".

## 7. Set up Hotspot logins

Skip this section unless you sell Hotspot access: customers who log in on a web page with a username and password
or a voucher.

1. In the panel, go to **System, App settings** and turn on **Hotspot**. While it is off, ISPGrid refuses Hotspot
   page logins (IPoE still works).
2. On the NAS, run the Hotspot setup wizard and answer its questions (the port, its address, the address pool
   and DNS):

   ```
   /ip hotspot setup
   ```

3. Point the Hotspot at ISPGrid. The wizard names its profile `hsprof1`:

   ```
   /ip hotspot profile set hsprof1 use-radius=yes login-by=http-chap,http-pap radius-accounting=yes radius-interim-update=5m
   /ip hotspot user profile set default shared-users=unlimited
   ```

   **Change:** `hsprof1` if your profile has another name. If IPoE customers share this port, add `mac` to
   `login-by`.

   The second line lets ISPGrid decide how many devices a customer may use. Without it, the NAS allows only one
   device per username.
4. Make sure the Hotspot's network has a NAT rule. The wizard usually adds one; if **IP, Firewall, NAT** has none
   for it, add it as in section 4.
5. In the panel, give Hotspot plans a speed but no pool.

**Check:** log in on the Hotspot page with a test customer, and they show up in **Online**.

## 8. Protect the NAS

A NAS with a public IP is attacked within minutes, mostly by password guessing. At the very least, switch off
what you do not use and allow management only from your office:

```
/ip service disable telnet,ftp
/ip service set www address=YOUR-OFFICE-IP/32
/ip service set winbox address=YOUR-OFFICE-IP/32
/ip service set ssh address=YOUR-OFFICE-IP/32
/ip service set api address=YOUR-OFFICE-IP/32
/ip service set api-ssl address=YOUR-OFFICE-IP/32
```

**Change:** `YOUR-OFFICE-IP` to the public IP you manage the NAS from.

Then add a firewall that drops everything else coming from the internet. The first rule keeps you in, so add the
rules in this order:

```
/ip firewall filter add chain=input src-address=YOUR-OFFICE-IP/32 action=accept comment="Admin access"
/ip firewall filter add chain=input connection-state=established,related action=accept
/ip firewall filter add chain=input connection-state=invalid action=drop
/ip firewall filter add chain=input protocol=icmp action=accept
/ip firewall filter add chain=input in-interface=wg-ispgrid action=accept comment="ISPGrid server (disconnects)"
/ip firewall filter add chain=input in-interface-list=WAN action=drop comment="Drop the rest from the internet"
```

**Change:** `YOUR-OFFICE-IP`. With an L2TP install use `in-interface=l2tp-ispgrid`; with a LAN install
`src-address=SERVER-LAN-IP` instead of `in-interface=wg-ispgrid`.

The ISPGrid rule matters: without it, **Disconnect** in the panel cannot reach the NAS.

If you turned on RADIUS debug logging while testing, turn it off again: it writes customers' passwords to the
log.

## 9. Check that it works

1. **Log in:** a test customer connects and shows up in **Online**. If a login is refused, the **Login log** says
   why. An accepted login shows the IP the customer got once the NAS sends its accounting (within a few seconds).
2. **Internet:** from the customer, ping `8.8.8.8` and open a website. If it fails, check the NAT rule (section 4)
   and the PPPoE profile (section 2).
3. **Disconnect:** click **Disconnect** on the customer in the panel. The connection drops and comes back within
   seconds.
4. **Notice page:** set the test customer to **Inactive**. After they reconnect, an `http://` website shows your
   notice page.

## 10. accel-ppp (PPPoE)

[accel-ppp](https://github.com/accel-ppp/accel-ppp) is a PPPoE server for Linux. ISPGrid works with it as a NAS for
PPPoE customers. Tested with accel-ppp 1.15 on Ubuntu 24.04.

**What works, and what does not**

- PPPoE logins (PAP, CHAP, MS-CHAP), the plan's upload and download speed, pools and the disabled pool, static IPs,
  MAC binding and the device limit, **Online**, usage, and **Disconnect** in the panel.
- Hotspot and IPoE need a MikroTik NAS.
- Burst, priority and minimum speed are ignored: customers get the plain upload and download speed.
- Address lists are ignored.
- A data limit or fair usage speed takes effect at the customer's next login, not the moment the limit is reached.

While you have an accel-ppp or VyOS NAS, the plan and customer forms show these as warnings.

**Before you start:** accel-ppp is installed and runs as the `accel-ppp` service, `nftables` is installed, and
both ports exist: the one your customers are on (a port, a VLAN such as `eth1.103`, or a bridge) and the internet
port. The config does not create them.

### If you installed with WireGuard: the tunnel, by hand

The peer script prints commands for MikroTik, but its values work for any WireGuard setup.

1. **On the ISPGrid server**, run `sudo /opt/ispgrid/deploy/wireguard/wg-add-peer.sh office-nas`.
2. **On the NAS**, write `/etc/wireguard/wg-ispgrid.conf` with the values from the lines it printed:

   ```ini
   [Interface]
   PrivateKey = NAS-PRIVATE-KEY
   Address = NAS-TUNNEL-IP/24

   [Peer]
   PublicKey = SERVER-PUBLIC-KEY
   Endpoint = SERVER-PUBLIC-ADDRESS:PORT
   AllowedIPs = SERVER-TUNNEL-IP/32
   PersistentKeepalive = 25
   ```

   | In the file | In the printed lines |
   |---|---|
   | `PrivateKey` | `private-key=` in `/interface wireguard add` |
   | `Address` | `address=` in `/ip address add`, with its prefix (such as `/24`) |
   | `PublicKey` | `public-key=` in `/interface wireguard peers add` |
   | `Endpoint` | `endpoint-address=` and `endpoint-port=`, joined with `:` |
   | `AllowedIPs` | `allowed-address=` |

   Then start it: `sudo systemctl enable --now wg-quick@wg-ispgrid`.
3. Leave out the `/radius` and NAT lines: the panel prints the RADIUS part and the NAT rules for accel-ppp. In the
   panel, the NAS's **IP address** is its tunnel address.

With an L2TP install, ISPGrid gives no help for accel-ppp: set up the L2TP client on the NAS yourself. WireGuard is
the easier path.

### Add the NAS and print its config

1. **In the panel**, check the pools first (section 2, "Create the pools"): a pool for PPPoE customers in
   **Network, Pools** and the **Disabled pool** under **System, FreeRADIUS**. You do not create them on the NAS:
   the config below does.
2. Go to **Network, NAS** and click **Add NAS**:
   - **Type:** accel-ppp.
   - **IP address:** the address the NAS sends RADIUS from: its tunnel address, or its LAN address when it sits on
     the server's LAN.
   - **Secret:** click **Generate a secret**. A secret you type yourself may not contain `#`: accel-ppp and VyOS
     read it as the start of a comment.
   - **Require Message-Authenticator:** leave it on. The config below has `blast-protection=1`, which makes
     accel-ppp send it. Switched off, the NAS is open to the Blast-RADIUS attack.

   Save.
3. Click **Setup** on the NAS's row and fill in the pool, the **NAS address for PPPoE** (as in section 2: never your
   upstream gateway's address) and both ports. The dialog prints the config below with your values filled in.
   Nothing you type there is saved, and ISPGrid does not connect to the NAS. On a fresh install, the setup page does
   the same for your first NAS.
4. **On the NAS, as root:** put the first block into `/etc/accel-ppp.conf` (keep a copy of the old one), the
   second into `/etc/ispgrid.nft`, and run the commands of the third.

This is what it prints, with this guide's example values:

<details>
<summary><code>/etc/accel-ppp.conf</code></summary>

```ini
# /etc/accel-ppp.conf for the NAS office-nas, made by ISPGrid.
# Keep the [shaper] lines when you edit this file.

[modules]
log_file
pppoe
auth_pap
auth_chap_md5
auth_mschap_v1
auth_mschap_v2
radius
ippool
shaper
sigchld

[core]
log-error=/var/log/accel-ppp/core.log
thread-count=4

[ppp]
min-mtu=1280
mtu=1492
mru=1492
ipv4=require
ipv6=deny
lcp-echo-interval=20
lcp-echo-failure=3

[pppoe]
interface=eth1
ac-name=office-nas
ip-pool=pppoe

[dns]
dns1=8.8.8.8
dns2=1.1.1.1

[radius]
nas-identifier=office-nas
nas-ip-address=NAS-IP
bind=NAS-IP
gw-ip-address=10.255.255.1
server=RADIUS-SERVER-IP,THE-SECRET-OF-THIS-NAS-IN-ISPGRID,auth-port=1812,acct-port=1813,req-limit=0,fail-timeout=0,max-fail=0,weight=1
dae-server=NAS-IP:3799,THE-SECRET-OF-THIS-NAS-IN-ISPGRID
acct-interim-interval=300
acct-on=1
timeout=3
max-try=3
blast-protection=1

[ip-pool]
gw-ip-address=10.255.255.1
attr=Framed-Pool
10.50.1.2-254,name=pppoe
10.0.0.2-255,name=disabled_pool
10.0.1.0-255,name=disabled_pool
10.0.2.0-255,name=disabled_pool
10.0.3.0-255,name=disabled_pool
10.0.4.0-255,name=disabled_pool
10.0.5.0-255,name=disabled_pool
10.0.6.0-255,name=disabled_pool
10.0.7.0-254,name=disabled_pool

# Without the [shaper] lines below customers get no speed limit: they make accel-ppp read the speed
# ISPGrid sends in Mikrotik-Rate-Limit.
[shaper]
vendor=Mikrotik
attr=Mikrotik-Rate-Limit

[log]
log-file=/var/log/accel-ppp/accel-ppp.log
log-emerg=/var/log/accel-ppp/emerg.log
level=3
copy=0

[cli]
tcp=127.0.0.1:2001
telnet=127.0.0.1:2000
```

</details>

**Change:** `RADIUS-SERVER-IP` to the ISPGrid server's address as the NAS reaches it, `NAS-IP` to the NAS's
**IP address** in the panel, `THE-SECRET-OF-THIS-NAS-IN-ISPGRID` to its secret, and the ports, pools and
`10.255.255.1` to your own.

Keep the `[shaper]` lines when you edit the file: without them accel-ppp ignores the speed ISPGrid sends, and
customers get no speed limit. The `[ip-pool]` names must match the panel's pool names exactly. A customer whose plan
and account have no pool gets an address from the `ip-pool=` pool under `[pppoe]`.

```
table ip ispgrid {}
delete table ip ispgrid
# ISPGrid: NAT and MSS clamping for PPPoE customers; disabled customers get the notice page and DNS only.
table ip ispgrid {
    chain prerouting {
        type nat hook prerouting priority dstnat; policy accept;
        ip saddr 10.0.0.0/21 tcp dport 80 dnat to RADIUS-SERVER-IP:8088
    }
    chain postrouting {
        type nat hook postrouting priority srcnat; policy accept;
        ip saddr 10.50.1.0/24 oifname "eth0" masquerade
        ip saddr 10.0.0.0/21 udp dport 53 oifname "eth0" masquerade
        ip daddr RADIUS-SERVER-IP tcp dport 8088 masquerade
    }
    chain forward {
        type filter hook forward priority mangle; policy accept;
        iifname "ppp*" tcp flags syn tcp option maxseg size set rt mtu
        oifname "ppp*" tcp flags syn tcp option maxseg size set rt mtu
    }
}
```

The rules give customers internet (NAT out of the internet port), fix the packet size on PPPoE links (MSS), and let
expired and disabled customers reach only the notice page and DNS (section 5): fill in the notice page under
**System, App settings**. The last NAT rule brings the notice page back to them through the NAS. Do not add a NAT
rule for the disabled pool. The first two lines let you load the file again after a change without doubling the
rules.

```bash
mkdir -p /var/log/accel-ppp
printf 'net.ipv4.ip_forward=1\nnet.ipv4.ip_nonlocal_bind=1\n' > /etc/sysctl.d/90-ispgrid.conf
sysctl --system
printf '%s\n' '[Unit]' 'Description=ISPGrid NAT rules for PPPoE customers' 'Before=accel-ppp.service' '[Service]' 'Type=oneshot' 'RemainAfterExit=yes' 'ExecStart=/usr/sbin/nft -f /etc/ispgrid.nft' 'ExecStop=-/usr/sbin/nft delete table ip ispgrid' '[Install]' 'WantedBy=multi-user.target' > /etc/systemd/system/ispgrid-nftables.service
systemctl daemon-reload
systemctl enable ispgrid-nftables
systemctl restart ispgrid-nftables
systemctl restart accel-ppp
```

These make the log folder accel-ppp writes to, turn on IP forwarding, add a small `ispgrid-nftables` service
that loads only `/etc/ispgrid.nft` now and at every boot, and restart accel-ppp. Your other firewall rules (ufw,
Docker, fail2ban) stay as they are: do not enable the stock `nftables` service for these rules, because its
`/etc/nftables.conf` starts with `flush ruleset`.
The `ip_nonlocal_bind` line lets accel-ppp open its **Disconnect** port when it starts before a WireGuard tunnel
has brought up the NAS's address. Restarting accel-ppp drops every customer online on this NAS: on a live NAS, do
it at a quiet time.

### Static IPs

A static IP from the panel works on accel-ppp too, also outside the NAS's pools: accel-ppp adds the route to the
customer's connection itself. A public block must be routed to the NAS by your upstream provider. A private block
needs a NAT rule: add a line like the pool's to the `postrouting` chain of `ispgrid.nft`, for example
`ip saddr 10.70.0.0/24 oifname "eth0" masquerade`, run `systemctl restart ispgrid-nftables`, and add it again
whenever you paste a new file from the panel.

### NAS behind NAT

If the NAS reaches the ISPGrid server through NAT, so its RADIUS packets leave with another address, put the address
ISPGrid sees in the NAS's **IP address** field. The config prints that address in `bind=` and `dae-server=` too, and
those two need the NAS's own address: change them before you save the file. Forward UDP port 3799 from the address
ISPGrid sees to the NAS, or **Disconnect** in the panel cannot reach it.

### Protect the NAS

Allow management (SSH) only from your office, and allow UDP port 3799 (**Disconnect**) only from the ISPGrid
server: through the tunnel, or from its LAN address.

**Check:** as in section 9. If logins are refused and the NAS page shows "Requests are being dropped", the
`blast-protection=1` line is missing.

## 11. VyOS (PPPoE)

ISPGrid works with VyOS as a NAS for PPPoE customers. Tested with VyOS 2026.11 rolling; the commands use the
syntax of VyOS 1.5 and the rolling release, not 1.4 LTS. What works and what does not is the same as for accel-ppp
(section 10): PPPoE only, upload and download speed only, no address lists, and a data limit takes effect at the
next login.

**Before you start:** both ports exist: the one your customers are on (`eth1`, or a VLAN such as `eth1.103`)
and the internet port. The commands do not create them.

### If you installed with WireGuard: the tunnel, by hand

1. **On the ISPGrid server**, run `sudo /opt/ispgrid/deploy/wireguard/wg-add-peer.sh office-nas`.
2. **On the NAS**, with the values from the printed lines (where each one is: see the table in section 10):

   ```
   configure
   set interfaces wireguard wg0 address 'NAS-TUNNEL-IP/24'
   set interfaces wireguard wg0 private-key 'NAS-PRIVATE-KEY'
   set interfaces wireguard wg0 peer ispgrid public-key 'SERVER-PUBLIC-KEY'
   set interfaces wireguard wg0 peer ispgrid address 'SERVER-PUBLIC-ADDRESS'
   set interfaces wireguard wg0 peer ispgrid port 'PORT'
   set interfaces wireguard wg0 peer ispgrid allowed-ips 'SERVER-TUNNEL-IP/32'
   set interfaces wireguard wg0 peer ispgrid persistent-keepalive '25'
   commit
   save
   exit
   ```
3. Leave out the `/radius` and NAT lines: the panel prints the VyOS commands. In the panel, the NAS's **IP
   address** is its tunnel address.

With an L2TP install, ISPGrid gives no help for VyOS: set up the tunnel yourself. WireGuard is the easier path.

### Add the NAS and print its commands

1. **In the panel**, check the pools first, as for accel-ppp (section 10). You do not create them on the NAS: the
   commands below do.
2. Go to **Network, NAS** and click **Add NAS**: **Type** VyOS, the **IP address** the NAS sends RADIUS from,
   **Generate a secret** (a secret you type may not contain `#`), and leave **Require Message-Authenticator** on (the commands below make VyOS send it).
   Save.
3. Click **Setup** on the NAS's row and fill in the pool, the **NAS address for PPPoE** and both ports. The dialog
   prints two blocks with your values filled in. Paste both in the VyOS console, in this order.

This is what it prints, with this guide's example values. First, RADIUS:

```
configure
set service pppoe-server authentication mode 'radius'
set service pppoe-server authentication radius server RADIUS-SERVER-IP key 'THE-SECRET-OF-THIS-NAS-IN-ISPGRID'
set service pppoe-server authentication radius nas-identifier 'office-nas'
set service pppoe-server authentication radius nas-ip-address 'NAS-IP'
set service pppoe-server authentication radius source-address 'NAS-IP'
set service pppoe-server authentication radius accounting-interim-interval '300'
set service pppoe-server authentication radius rate-limit enable
set service pppoe-server authentication radius rate-limit vendor 'Mikrotik'
set service pppoe-server authentication radius rate-limit attribute 'Mikrotik-Rate-Limit'
set service pppoe-server authentication radius dynamic-author server 'NAS-IP'
set service pppoe-server authentication radius dynamic-author port '3799'
set service pppoe-server authentication radius dynamic-author key 'THE-SECRET-OF-THIS-NAS-IN-ISPGRID'
set service pppoe-server authentication radius message-authenticator include-access-request
set service pppoe-server authentication radius message-authenticator require-access-response
commit
save
exit
```

The `rate-limit` lines make VyOS apply the speed ISPGrid sends: without them customers get no speed limit. The
`dynamic-author` lines let **Disconnect** in the panel reach the NAS.

Then PPPoE and NAT:

```
configure
set service pppoe-server interface 'eth1'
set service pppoe-server access-concentrator 'office-nas'
set service pppoe-server gateway-address '10.255.255.1'
delete service pppoe-server client-ip-pool 'pppoe'
set service pppoe-server client-ip-pool 'pppoe' range '10.50.1.2-10.50.1.254'
delete service pppoe-server client-ip-pool 'disabled_pool'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.0.2-10.0.0.255'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.1.0-10.0.1.255'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.2.0-10.0.2.255'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.3.0-10.0.3.255'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.4.0-10.0.4.255'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.5.0-10.0.5.255'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.6.0-10.0.6.255'
set service pppoe-server client-ip-pool 'disabled_pool' range '10.0.7.0-10.0.7.254'
set service pppoe-server default-pool 'pppoe'
set service pppoe-server name-server '8.8.8.8'
set service pppoe-server name-server '1.1.1.1'
set service pppoe-server mtu '1492'
set service pppoe-server session-control 'disable'
set nat source rule 100 source address '10.50.1.0/24'
set nat source rule 100 outbound-interface name 'eth0'
set nat source rule 100 translation address 'masquerade'
set nat source rule 100 description 'ISPGrid: PPPoE customers'
set nat source rule 101 source address '10.0.0.0/21'
set nat source rule 101 protocol 'udp'
set nat source rule 101 destination port '53'
set nat source rule 101 outbound-interface name 'eth0'
set nat source rule 101 translation address 'masquerade'
set nat source rule 101 description 'ISPGrid: DNS for disabled customers'
set nat destination rule 100 source address '10.0.0.0/21'
set nat destination rule 100 protocol 'tcp'
set nat destination rule 100 destination port '80'
set nat destination rule 100 translation address 'RADIUS-SERVER-IP'
set nat destination rule 100 translation port '8088'
set nat destination rule 100 description 'ISPGrid: notice page'
set nat source rule 102 destination address 'RADIUS-SERVER-IP'
set nat source rule 102 protocol 'tcp'
set nat source rule 102 destination port '8088'
set nat source rule 102 translation address 'masquerade'
set nat source rule 102 description 'ISPGrid: notice page replies'
set interfaces ethernet eth0 ip adjust-mss '1452'
commit
save
exit
```

**Change:** `RADIUS-SERVER-IP`, `NAS-IP` and `THE-SECRET-OF-THIS-NAS-IN-ISPGRID` as for accel-ppp, and the ports,
pools and `10.255.255.1` to your own.

- The pool names must match the panel's pool names exactly.
- NAT rule 100 gives customers internet; rules 101, 102 and the destination rule let expired and disabled
  customers reach only the notice page and DNS (section 5). Do not add a NAT rule for the disabled pool.
- `adjust-mss` fixes the packet size for PPPoE customers. On a port that is not an ethernet port or one of its
  VLANs, the panel prints a reminder to set it by hand instead.
- If other rules on your VyOS already use the numbers 100 to 102, change the numbers before you paste. ISPGrid's own
  rules from an earlier paste are fine: the new paste sets them again.

### Pasting again

After you change a pool or a port in the dialog, paste the PPPoE block again:

- Each pool is deleted and set again in the same commit, so the new ranges replace the old ones instead of being
  added to them. On a new NAS the `delete` lines print `Nothing to delete`. That is expected.
- A pool you renamed in the panel stays on the NAS under its old name. Remove it by hand with
  `delete service pppoe-server client-ip-pool 'OLD-NAME'`, then `commit` and `save`.
- VyOS takes only letters, digits, `-` and `_` in the access concentrator name, so ISPGrid prints the NAS name with
  every other character changed to `-` (`Main NAS` becomes `Main-NAS`). RADIUS still gets the real name.
- Every commit that changes the PPPoE server restarts it, which drops every customer online on this NAS until their
  routers dial again. The RADIUS block counts too: it sits under `service pppoe-server`, so pasting it after a new
  secret drops everyone as well. A paste that changes nothing restarts nothing. On a live NAS, do it at a quiet time.

### Static IPs

A static IP from the panel works on VyOS too. A public block must be routed to the NAS by your upstream provider. A
private block needs its own source NAT rule, like rule 100 with your block, for example
`set nat source rule 110 source address '10.70.0.0/24'` plus the `outbound-interface` and `translation` lines.

### NAS behind NAT

If the NAS reaches the ISPGrid server through NAT, so its RADIUS packets leave with another address, put the address
ISPGrid sees in the NAS's **IP address** field. The RADIUS block prints that address in `source-address` and
`dynamic-author server` too, and those two need the NAS's own address: change them before you paste. Forward UDP
port 3799 from the address ISPGrid sees to the NAS, or **Disconnect** in the panel cannot reach it.

### Protect the NAS

Allow SSH only from your office, and UDP port 3799 (**Disconnect**) only from the ISPGrid server.

**Check:** as in section 9. If logins are refused and the NAS page shows "Requests are being dropped", the
`message-authenticator` lines are missing.

## If something does not work

| What you see | Why | What to do |
|---|---|---|
| The internet stops for everyone when the first customer connects | The PPPoE profile's local address is your upstream gateway's address | Give the NAS its own address on `lo` (section 2) |
| Logins fail with "could not determine remote IP address" | The PPPoE profile has no local address | Section 2 |
| Customers connect but nothing opens | No NAT rule for their network, or a typo in its address | Section 4 |
| Customers can ping `8.8.8.8` but websites do not open | No DNS servers in the PPPoE profile | Section 2 |
| A customer gets "address pool not found" | A pool in the panel, or the disabled pool, is missing on the NAS | Create it with the same name (section 2) |
| Expired customers get nothing, not even the notice page | No notice page rule, or for IPoE no route for the disabled pool | Sections 5 and 6 |
| Expired customers still have internet | No filter rules for the disabled pool, or they are below a rule that accepts forwarded traffic | Section 5 |
| A login is refused with a wrong secret, or the NAS gets no answer | The secret on the NAS differs from the panel | Copy it again from **Network, NAS** (eye icon) into `/radius` on the NAS (section 1) |
| An IPoE device sees a Hotspot login page | Its IP is not the one the panel gave the customer | Fix the IP; set up the message page (section 6) |
| **Disconnect** in the panel does nothing | `/radius incoming` is off, or the firewall drops it | Sections 1 and 8 |
| A Hotspot customer cannot log in on a second device | The Hotspot user profile allows one device | Section 7, step 3 |
| Customers on accel-ppp or VyOS get no speed limit | The `[shaper]` lines (accel-ppp) or the `rate-limit` lines (VyOS) are missing | Sections 10 and 11 |
| The NAS page says "Requests are being dropped" for an accel-ppp or VyOS NAS | The NAS does not send Message-Authenticator | Add the setting the badge names (sections 10 and 11) |
