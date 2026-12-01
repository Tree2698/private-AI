# PDF

Uploaded PDFs are supplied natively to the configured visual models. Scanned pages, images and charts can be inspected through that input. read_file returns extracted text only; absence of extracted text does not mean the native PDF is empty. Long/older PDFs may fall back to text when context byte limits are reached; follow the explicit message note and ask for relevant pages when needed.

To create a PDF use create_document with .pdf filename, title, sections: [{heading,text}], and optional table: {headers,rows}. Chinese text is supported. Maximum 60 sections, 200 table rows and 20 columns. Use plain text for layout. Return the real download_url; never substitute a sandbox path.
