"""Speaks narration.json with Kokoro (open-source neural TTS, runs offline) into voice/*.wav.

Setup (once, in a venv): pip install kokoro-onnx==0.4.7 soundfile
Model files (from github.com/thewh1teagle/kokoro-onnx/releases, tag model-files-v1.0):
  kokoro-v1.0.onnx, voices-v1.0.bin  -> pass their folder as --model-dir
Usage: python kokoro_tts.py --dir <this folder> --model-dir <model folder> [--voice af_heart] [--speed 0.95]
"""
import argparse, json, os
import numpy as np
import soundfile as sf
from kokoro_onnx import Kokoro

ap = argparse.ArgumentParser()
ap.add_argument('--dir', required=True)
ap.add_argument('--model-dir', required=True)
ap.add_argument('--voice', default='af_heart')
ap.add_argument('--speed', type=float, default=0.95)
ap.add_argument('--sample', help='write one sample line per comma-separated voice instead')
a = ap.parse_args()

k = Kokoro(os.path.join(a.model_dir, 'kokoro-v1.0.onnx'), os.path.join(a.model_dir, 'voices-v1.0.bin'))
out = os.path.join(a.dir, 'voice'); os.makedirs(out, exist_ok=True)
narration = json.load(open(os.path.join(a.dir, 'narration.json'), encoding='utf-8'))

def speak(text, voice):
    audio, rate = k.create(text, voice=voice, speed=a.speed, lang='en-us')
    return np.asarray(audio, dtype=np.float32), rate

if a.sample:
    parts, rate = [], 24000
    for v in a.sample.split(','):
        audio, rate = speak(f'Hi, this is the voice {v.split("_")[1]}. ' + narration['06-domains'], v)
        parts += [audio, np.zeros(int(rate * 0.8), dtype=np.float32)]
    sf.write(os.path.join(a.dir, 'voice-samples.wav'), np.concatenate(parts), rate, subtype='PCM_16')
else:
    for key, text in narration.items():
        audio, rate = speak(text, a.voice)
        sf.write(os.path.join(out, key + '.wav'), audio, rate, subtype='PCM_16')
        print(key, round(len(audio) / rate, 1), 's')
