# Reporting a security problem in Cliezoo

Thank you for looking. A problem reported quietly and fixed quickly is worth
more to the people running this plugin than one found in the wild, and we would
rather hear about it from you.

## How to report one

Email **hello@degird.com** with:

- what the problem is, in a sentence;
- how to reproduce it — the smallest set of steps that shows it;
- which version of Cliezoo, WordPress and PHP you saw it on;
- what an attacker could do with it, if that is not obvious.

Please do not open a public issue, post it in a support forum, or put it in a
pull request. Those are read by everybody, including people who would use it
before a fix exists.

If you would rather encrypt the report, say so in a first email with no details
and we will send a key.

> **Owner task before 1.0:** the address above must be a real, monitored mailbox,
> and Cliezoo should be listed with a vulnerability disclosure programme
> (Patchstack or Wordfence) so reports reaching them are routed here as well.
> Neither has been set up from this repository: creating accounts with outside
> services is the owner's decision, and this file says so rather than implying a
> process that does not exist yet.

## What happens next

| When | What we do |
|---|---|
| Within 3 working days | We acknowledge the report and say whether we can reproduce it. |
| Within 10 working days | We tell you our assessment: severity, whether it is in Cliezoo or in something it depends on, and roughly when a fix will ship. |
| On release | We ship the fix, and the release notes say a security problem was fixed and in which area. |
| After release | We credit you by name, or not, exactly as you prefer. |

If we cannot reproduce it we will say so and ask for more, rather than closing it
quietly.

## What counts

Cliezoo holds a studio's clients, contracts, invoices and files, and it gives
people outside the studio — clients, and anybody with a public link — a way in.
The things we most want to hear about:

- **Reading somebody else's records.** Any way a client, a contractor, a
  restricted team member or a stranger reads a record the permission rules say
  they cannot. This includes reading a record through a list, a report, an export
  or a public link, not only through its own screen.
- **Public links.** Any way a link's passcode, expiry, revocation or rate limit
  can be bypassed, or a link for one purpose used to reach something else.
- **Signatures and documents.** Any way what a client signed can be changed
  afterwards, or a signature's evidence forged or replaced.
- **Money.** Any way an invoice, payment, credit note or gateway callback can be
  made to record money that did not move, or to move money to somewhere else.
- **Secrets.** Any way an encrypted secret — a gateway key, an AI provider key, a
  stored password — comes back out through the REST API, a log, an export or an
  error message.
- **Files.** Path traversal, serving a file to somebody who may not download it,
  or uploading something that is then executed.
- **The usual web problems** where they apply: SQL injection, stored or reflected
  XSS, CSRF on a state-changing route, SSRF, and privilege escalation.
- **Agents.** Any way an outside AI agent reaches an operation the tool
  catalogue says it may not, or a client's own words are treated as an
  instruction to one.

## What does not count

These are known, deliberate, and documented — a report about them will get a
polite explanation rather than a fix:

- **A public link is a credential.** Anybody holding the address can open what it
  points at, which is the point of it: a client should not need an account to read
  a quote. Links are rate limited by address, can carry a passcode and an expiry,
  log every open, and can be revoked. "I could open it without signing in" is the
  design.
- **A signed file address works for anybody who has it**, for as long as its
  signature is valid — minutes, not days. Same reasoning.
- **An application password can do what its user can do.** That is WordPress's
  own model. An agent's least-privilege role narrows it; the password itself is
  not a second permission system.
- **Self-XSS**, missing headers with no exploit behind them, results from an
  automated scanner with nothing reproduced, denial of service by volume, and
  anything that needs an administrator to attack their own site.
- **Problems in WordPress core, in another plugin, or in a host's
  configuration.** Tell us anyway if Cliezoo makes one worse, and say how.

## Versions

Security fixes go to the current release of Cliezoo. There is no long-term
support branch. If you are running something older, the fix is to update.

## Testing safely

Please test against a site of your own — a local install or a staging copy — and
never against somebody else's. Do not send test payments through a live gateway,
do not email real clients from a site you do not own, and do not access, change
or delete data that is not yours. A report that required somebody else's data to
find is a report we cannot act on without also reporting you.
