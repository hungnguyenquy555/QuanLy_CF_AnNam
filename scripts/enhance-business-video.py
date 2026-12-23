"""Reproducible source-preserving edit. No synthetic application screens or clicks."""
import json
import os
from pathlib import Path
import subprocess
import sys

sys.path.insert(0, str(Path(os.environ['LOCALAPPDATA']) / 'Temp/annam-video-tools'))
import imageio_ffmpeg

source = Path.home() / 'Downloads/Luồng Nghiệp Vụ An Nam Cafe.mp4'
output = Path.home() / 'Downloads/AnNamCafe_HuongDanNghiepVu.mp4'
ffmpeg = imageio_ffmpeg.get_ffmpeg_exe()
# Source recording already contains Vietnamese narration, subtitles, chapter tabs,
# mouse pointer and the 113,000 VND order. Preserve their timing exactly.
# During counter confirmation, enlarge the actual source interface to 87.5% width.
graph = (
    '[0:v]split=2[base][detail];'
    '[detail]crop=1280:580:560:145,scale=1680:761:flags=lanczos,'
    'drawbox=x=1108:y=619:w=332:h=69:color=0xE5A23B:thickness=4,'
    'format=rgba,fade=t=in:st=93.5:d=0.4:alpha=1,fade=t=out:st=103:d=0.5:alpha=1[detailview];'
    '[base]drawbox=x=0:y=112:w=1920:h=820:color=0xF6F3ED:t=fill:enable=between(t\\,93.5\\,103.5),'
    'drawbox=x=0:y=1058:w=1920:h=22:color=0x2E1D13:t=fill[background];'
    '[background][detailview]overlay=120:145:enable=between(t\\,93.5\\,103.5),'
    "drawtext=font='Segoe UI':"
    'text=An Nam Café:fontsize=21:fontcolor=0x79452B:x=28:y=28,'
    'drawbox=x=0:y=1058:w=1920:h=4:color=0xDDA13A:t=fill[v]'
)
command = [ffmpeg, '-y', '-i', str(source), '-filter_complex', graph,
           '-map', '[v]', '-map', '0:a:0', '-c:v', 'libx264', '-preset', 'fast',
           '-crf', '18', '-pix_fmt', 'yuv420p', '-r', '30',
           '-af', 'loudnorm=I=-16:TP=-1.5:LRA=11', '-c:a', 'aac',
           '-b:a', '192k', '-ar', '48000', '-movflags', '+faststart',
           '-metadata', 'title=An Nam Café – Hướng dẫn nghiệp vụ', str(output)]
log = output.with_suffix('.render.log')
with log.open('w', encoding='utf-8') as handle:
    result = subprocess.run(command, stdout=handle, stderr=handle)
if result.returncode:
    raise RuntimeError(f'Render failed, see {log}')
print(json.dumps({'output': str(output), 'bytes': output.stat().st_size,
                  'mode': 'source-preserving edit; no rerecorded interactions'}, ensure_ascii=False))
