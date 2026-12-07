import glob, os, shutil, subprocess, sys
from PIL import Image, ImageDraw, ImageFont

SRC = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'shots')
OUT_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'recordings')
WORK = os.path.join(os.path.dirname(__file__), 'frames')
W, H = 1920, 1200
BAR = 96
FPS = 10
HOLD, FADE = 34, 6  # frames at 10 fps: 3.4 s hold, 0.6 s cross-fade

SCENES = [
    ('01-login', 'Sign in', 'Session cookie + CSRF; every sensitive action is audited'),
    ('02-dashboard', 'Dashboard', 'Live figures only: SMTP auth 100% from real tests against the local sandbox'),
    ('03-dashboard-2', 'Dashboard', 'Domain authentication, capacity and recent infrastructure errors'),
    ('04-golive', 'Go-live checklist', 'What still blocks the pilot, measured from live data'),
    ('05-golive-2', 'Go-live checklist', 'Health-gated warm-up ramp: limits rise only while bounce and complaint rates stay low'),
    ('06-domains', 'Domains', 'Inventory with MX / SPF / DKIM / DMARC status and readiness'),
    ('07-add-domain', 'Add domain', 'Only the domain name is needed'),
    ('08-add-domain-detected', 'Add domain: detected automatically', 'DNS host from nameservers, registrar from RDAP, mail provider picked; records to add'),
    ('09-dns', 'DNS', 'Connect DNS without choosing a provider: API, Domain Connect or copy-paste'),
    ('10-dns-detect', 'DNS: Detect & link all', 'Read-only detection result for every domain'),
    ('11-dns-drawer', 'DNS: domain drawer', 'Existing SPF is merged, existing DMARC kept; nothing is written without approval'),
    ('12-mailboxes', 'Mailboxes', 'SMTP login verified (Auth OK); DNS still failing, so status is Warning'),
    ('13-mailbox-detail', 'Mailbox detail', 'Credential stored encrypted (write-only), retry, pause, rotate, safe test email'),
    ('14-export-menu', 'Mailboxes: Export', 'Instantly and Smartlead files in Maildoso\'s exact layout; with passwords for owners only'),
    ('15-send-to-tool', 'Send to tool', 'Push verified mailboxes to Instantly / Smartlead through their APIs, no files'),
    ('16-provisioning', 'Provisioning', 'Queue-based mailbox creation, verification steps and bulk allocation'),
    ('17-providers', 'Providers & SMTP', 'Each provider is an adapter behind one interface'),
    ('18-add-provider-maildoso', 'Add provider: Maildoso API', 'Lookup, inventory import with preview; paid creation stays off unless enabled'),
    ('19-reputation', 'Reputation', 'Blocklists for domains and sending IPs, PTR checks'),
    ('20-campaigns', 'Campaigns', 'Permission-based sending with enforced limits, unsubscribe and bounce handling'),
    ('21-pilot', 'Pilot & placement', 'Go / no-go checks per cohort; "insufficient data" instead of guesses'),
    ('22-suppressions', 'Suppressions', 'Unsubscribes, hard bounces and complaints are never mailed again'),
    ('23-activity', 'Activity log', 'Audit trail of every sensitive operation, secrets redacted'),
    ('24-settings', 'Settings', 'System configuration, security model, administrators'),
    ('25-settings-2', 'Settings', 'DNS API accounts, sending tools and API tokens'),
    ('26-light', 'Light theme', 'Every page works in light and dark'),
]

def font(size, bold=False):
    for f in (['segoeuib.ttf', 'arialbd.ttf'] if bold else ['segoeui.ttf', 'arial.ttf']):
        p = os.path.join(r'C:\Windows\Fonts', f)
        if os.path.exists(p):
            return ImageFont.truetype(p, size)
    return ImageFont.load_default()

F_TITLE, F_SUB, F_NUM = font(36, True), font(25), font(22, True)
F_BIG, F_MED = font(80, True), font(33)
BG, ACCENT, TEXT, MUTED = (11, 13, 19), (109, 124, 255), (231, 233, 240), (150, 156, 175)

def find(tag):
    hits = glob.glob(os.path.join(SRC, f'{tag}.png'))
    if not hits:
        sys.exit(f'missing frame {tag}')
    return hits[0]

def scene(i, tag, title, sub):
    shot = Image.open(find(tag)).convert('RGB').resize((W, H - BAR), Image.LANCZOS)
    im = Image.new('RGB', (W, H), BG)
    im.paste(shot, (0, 0))
    d = ImageDraw.Draw(im)
    d.rectangle([0, H - BAR, W, H], fill=(17, 20, 30))
    d.rectangle([0, H - BAR, W, H - BAR + 3], fill=ACCENT)
    d.rounded_rectangle([30, H - BAR + 24, 105, H - 21], radius=12, fill=ACCENT)
    num = f'{i:02d}'
    d.text((67, H - BAR / 2 + 1), num, font=F_NUM, fill=(255, 255, 255), anchor='mm')
    d.text((129, H - BAR / 2 - 15), title, font=F_TITLE, fill=TEXT, anchor='lm')
    d.text((129, H - BAR / 2 + 22), sub, font=F_SUB, fill=MUTED, anchor='lm')
    d.text((W - 30, H - BAR / 2), 'MailInfra · MVP 1', font=F_SUB, fill=MUTED, anchor='rm')
    return im

def card(lines):
    im = Image.new('RGB', (W, H), BG)
    d = ImageDraw.Draw(im)
    for r in range(0, 630, 9):  # soft accent glow
        a = max(0, 40 - r // 18)
        d.ellipse([W - 450 - r, -300 - r, W + 150 + r, 300 + r], outline=(20 + a // 3, 22 + a // 3, 40 + a))
    d.rounded_rectangle([W / 2 - 51, 315, W / 2 + 51, 417], radius=24, fill=ACCENT)
    d.text((W / 2, 366), 'M', font=font(54, True), fill=(255, 255, 255), anchor='mm')
    y = 495
    for text, f, c in lines:
        d.text((W / 2, y), text, font=f, fill=c, anchor='mm')
        y += 96 if f is F_BIG else 60
    return im

intro = card([('MailInfra', F_BIG, TEXT), ('Internal email infrastructure & mailbox provisioning · MVP 1', F_MED, MUTED),
              ('Walkthrough of what is built so far · 7 Dec 2026', F_SUB, MUTED), ('Local dev panel with clearly labelled demo data (SMTP sandbox) · captured at 2x', F_SUB, MUTED)])
outro = card([('Built so far: M1–M7 + automatic domain setup', F_MED, TEXT), ('Provisioning · Sending engine · Pilot measurement · DNS automation', F_SUB, MUTED),
              ('Own mail server · Go-live readiness · Instantly / Smartlead export', F_SUB, MUTED),
              ('Next: deploy the panel, import the Maildoso mailboxes, run the pilot', F_MED, ACCENT)])

slides = [intro] + [scene(i + 1, *s) for i, s in enumerate(SCENES)] + [outro]


# ---- Narrated assembly: each slide holds for its voice clip (+ padding); fades between slides. ----
import wave
VOICE = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'voice')
keys = ['intro'] + [s[0] for s in SCENES] + ['outro']
LEAD, TAIL, FADE_S, STEP = 0.4, 0.8, 0.6, 0.1

def clip(k):
    w = wave.open(os.path.join(VOICE, k + '.wav'))
    return w.getparams(), w.readframes(w.getnframes()), w.getnframes() / w.getframerate()

shutil.rmtree(WORK, ignore_errors=True); os.makedirs(WORK)
concat, timeline, t = [], [], 0.0
params = None
for k, (key, s) in enumerate(zip(keys, slides)):
    p, frames, dur = clip(key)
    params = params or p
    hold = round(max(3.0, LEAD + dur + TAIL), 1)
    path = os.path.join(WORK, f's{k:02d}.png'); s.save(path)
    concat.append((path, hold)); timeline.append((t + LEAD, frames)); t += hold
    if k + 1 < len(slides):
        n = int(FADE_S / STEP)
        for i in range(1, n + 1):
            fp = os.path.join(WORK, f's{k:02d}_f{i}.png')
            Image.blend(s, slides[k + 1], i / (n + 1)).save(fp)
            concat.append((fp, STEP)); t += STEP
total = t

# One WAV track: silence, with each clip placed at its slide's start.
rate, width = params.framerate, params.sampwidth
buf = bytearray(int((total + 1) * rate) * width)
for start, frames in timeline:
    o = int(start * rate) * width
    buf[o:o + len(frames)] = frames
wav_path = os.path.join(WORK, 'voice.wav')
with wave.open(wav_path, 'wb') as w:
    w.setnchannels(1); w.setsampwidth(width); w.setframerate(rate); w.writeframes(bytes(buf))

lst = os.path.join(WORK, 'list.txt')
with open(lst, 'w', encoding='utf-8') as f:
    for path, d in concat:
        f.write(f"file '{path.replace(chr(92), '/')}'\nduration {d}\n")
    f.write(f"file '{concat[-1][0].replace(chr(92), '/')}'\n")

os.makedirs(OUT_DIR, exist_ok=True)
mp4 = os.path.join(OUT_DIR, 'mailinfra-walkthrough-2026-12-07.mp4')
subprocess.run(['ffmpeg', '-y', '-loglevel', 'error', '-f', 'concat', '-safe', '0', '-i', lst, '-i', wav_path,
                '-c:v', 'libx264', '-preset', 'slow', '-crf', '16', '-tune', 'stillimage', '-pix_fmt', 'yuv420p', '-r', '30',
                '-af', 'loudnorm=I=-16:TP=-1.5', '-c:a', 'aac', '-b:a', '128k', '-ar', '48000', '-shortest', '-movflags', '+faststart', mp4], check=True)
print(mp4, round(os.path.getsize(mp4) / 1e6, 1), 'MB', 'duration_s', round(total, 1))
