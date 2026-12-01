from io import BytesIO
import sys

from docx import Document
from docx.shared import Inches
from PIL import Image

image = BytesIO()
Image.new("RGB", (50, 30), (60, 120, 180)).save(image, "PNG")
image.seek(0)
document = Document()
paragraph = document.add_paragraph()
paragraph.add_run("唯一").bold = True
paragraph.add_run("锚点")
document.add_picture(image, width=Inches(1))
document.add_paragraph("重复")
document.add_paragraph("重复")
document.save(sys.argv[1])
