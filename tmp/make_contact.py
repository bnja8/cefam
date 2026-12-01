from pathlib import Path
from PIL import Image, ImageDraw
root=Path(r'C:\Users\Benjamin\Desktop\cefam\docs\diagramas_4mas1_farmacia_asistencial')
files=sorted(f for f in root.rglob('*.png') if f.name!='contact-sheet.png')
thumb_w,thumb_h=480,310
cells=[]
for f in files:
 im=Image.open(f).convert('RGB')
 im.thumbnail((thumb_w-20,thumb_h-42))
 c=Image.new('RGB',(thumb_w,thumb_h),'white')
 c.paste(im,((thumb_w-im.width)//2,32))
 d=ImageDraw.Draw(c)
 d.text((10,7),f.relative_to(root).as_posix(),fill='#123D4D')
 cells.append(c)
cols=3; rows=(len(cells)+cols-1)//cols
sheet=Image.new('RGB',(cols*thumb_w,rows*thumb_h),(222,229,232))
for i,c in enumerate(cells): sheet.paste(c,((i%cols)*thumb_w,(i//cols)*thumb_h))
sheet.save(root/'contact-sheet.png')
print('contact-sheet',len(files),'diagramas',sheet.size)
for f in files: print(f.relative_to(root),Image.open(f).size)
