# Walkthrough video

The narrated tour of the panel: what each page is for and how it works. The output is `recordings/mailinfra-walkthrough-<date>.mp4`, 1920×1200, about 7 minutes.

The video is **not in git** (`recordings/` is ignored). These files rebuild it, and everything runs locally:

| File | What it does |
|---|---|
| `narration.json` | The voiceover text, one entry per scene, plus intro and outro. Edit this to change what is said. |
| `capture.mjs` | Drives headless Chrome over CDP and captures each scene at 2× pixel density into `shots/`. It needs Node 20+ and Chrome. |
| `kokoro_tts.py` | Speaks `narration.json` with **Kokoro**, an open-source neural voice, into `voice/`. It runs offline and sounds human-like. The default voice is `af_heart`; see the setup lines at the top of the script. `--sample` writes a comparison of several voices. |
| `tts.ps1` | Fallback: a built-in Windows voice ("Microsoft Mark"). It's robotic, so use it only if Kokoro isn't available. |
| `make_video.py` | Captions the scenes and holds each one for as long as its narration. It then cross-fades between scenes and muxes the voice track with ffmpeg. It needs Python with Pillow, and ffmpeg. |

## Steps

1. Start `api`, `web`, the worker and `sandbox:smtp`.
2. Seed labelled demo data with a temporary owner user. Put that user's password in a local file outside the repo.
3. Run the three scripts, with `<dir>` set to this folder (the generated folders are git-ignored):
   1. `node capture.mjs <dir>/shots <password-file>`
   2. `python kokoro_tts.py --dir <dir> --model-dir <kokoro model folder>`
   3. `python make_video.py`
4. Remove the demo data and disable the temporary user.

Don't use the built-in browser pane for the frames: it returns about 800 px screenshots, and the video came out blurry.
