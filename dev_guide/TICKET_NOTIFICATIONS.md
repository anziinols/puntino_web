# Notifications of the Tickets page (the dashboard)

A pop-up on the phone or computer for each **banker**, **strong quinella** and **strong trifecta**, also when the app is
minimised or closed.

> **Paused since 29 December 2026**, until the predictions are accurate. Nothing is sent and the dashboard does not show
> *Notifications on this device*. Devices stay signed up, and the background check goes on saving tickets and results: leave its
> scheduled task running. To turn them on again, set `$ticketAlerts = true` in `app/Config/Puntino.php`, or
> `puntino.ticketAlerts = true` in `.env` for one site only.

## How it works

1. **Dashboard → Notifications on this device → Turn on.** The browser gives an address for this device; it is saved in
   `push_subscriptions` with the choices of the page (strong from 60, 70 or 80%, the biggest trifecta, race types; with up to 60 bets the tickets grow with the race). Every device has
   its own choices, and changing them on the page changes its notifications.
2. **A race is read on the odds of its last two minutes** (when the page says *Ready*): by an open dashboard or form guide, or by the
   background check `php spark tickets:watch`, which needs no page. The same check also adds the UK greyhound results
   of the day before, once a day, and judges our own 3 in them (`own-indicators-review.md`).
3. **`TicketNotifier` sends the message** through the browser maker's push service, which wakes the device. `ticket_alerts`
   records what each device was told, so it gets each of the three once per race, however many pages are open.
4. **`public/sw.js` shows the pop-up.** Clicking it opens the dashboard.

The background check also saves the tickets of every race and looks for results.

## Setting it up

1. Run the migration `2026-12-28-000030_CreatePushTables` (System → Migrations).
2. Start the background check every minute.

   **Windows (XAMPP)**, in PowerShell. `conhost --headless` keeps a black window from flashing up each minute:

   ```powershell
   $do   = New-ScheduledTaskAction -Execute 'conhost.exe' -Argument '--headless C:\xampp\php\php.exe C:\xampp\htdocs\puntino\spark tickets:watch'
   $when = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1)
   $how  = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
   Register-ScheduledTask -TaskName 'Puntino tickets' -Action $do -Trigger $when -Settings $how
   ```

   To stop it: `Unregister-ScheduledTask -TaskName 'Puntino tickets'`. It runs while you are signed in to Windows and the
   computer is awake, and needs MySQL running.

   **Linux or web hosting** (cron, as the user the web server runs as):

   ```
   * * * * * cd /path/to/puntino && php spark tickets:watch >/dev/null 2>&1
   ```

3. Open the dashboard on each phone and computer, turn the notifications on and press **Send a test**.

## What a device needs

| Device | Needs |
|---|---|
| Computer | Chrome, Edge or Firefox. The browser itself has to be running, a window need not be open. |
| Android | Chrome, or the installed app, on an **https** address. |
| iPhone, iPad | iOS 16.4 or later, on an **https** address, with the app added to the Home Screen and opened from there. |

Browsers allow notifications only on https; `http://localhost` is the one exception, and works only on the computer itself.

## Good to know

- Without the background check, notifications come only while the dashboard or a form guide is open. On a computer it may be minimised; a
  phone stops a minimised page after a while.
- The messages are signed with `writable/credentials/push-key.pem`, made on first use. If it is lost, each device subscribes
  again when its dashboard is next opened.
- Signing out does not turn the notifications off; the button does. A blocked or deleted user gets none.
- A message that was not delivered three minutes after the listed start is dropped.
- Problems are written to `writable/logs` ("Push:" and "Tickets:").
