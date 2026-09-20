function openPaintopsPriceList() {
  const priceWindow = window.open('', 'PaintClarityPriceList', 'width=650,height=700');
  const tableHtml = (window.paintopsPriceListCfg && window.paintopsPriceListCfg.tableHtml) || '';
  // THE MISSING VIEWPORT META IS WHY THIS WAS UNREADABLE ON A PHONE (Mike
  // 2026-09-20: "the text is small on a phone"). A document written into a
  // popup with no viewport tag is laid out by mobile browsers at a ~980px
  // virtual width and then scaled down to fit the screen, so every word
  // ends up around a third of its real size. Nothing was wrong with the
  // font; the page was being zoomed out. One meta tag fixes it, and the
  // rest below makes the table survive the narrower measure that follows.
  const html = '<!DOCTYPE html><html><head><title>Price List (Reference)</title>' +
    '<meta name="viewport" content="width=device-width, initial-scale=1">' +
    '<style>' +
      'body { font-family: sans-serif; padding: 20px; background: #f4f5f7; color: #23282d; font-size: 16px; line-height: 1.5; -webkit-text-size-adjust: 100%; }' +
      'h2 { margin-top: 0; font-size: 20px; }' +
      '.note-box { background: #fff8e5; border: 1px solid #f0d99b; border-radius: 8px; padding: 10px 14px; margin-bottom: 16px; font-size: 14px; color: #555; }' +
      // The table is the point of this window, so let it scroll sideways on
      // its own rather than forcing the whole page wide.
      '.po-pl-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }' +
      'table { border-collapse: collapse; width: 100%; font-size: 15px; }' +
      'th, td { padding: 9px 12px; text-align: left; border-bottom: 1px solid #e3e6ea; }' +
      'th { background: #fff; font-size: 13px; text-transform: uppercase; letter-spacing: .05em; color: #5b6673; white-space: nowrap; }' +
      '@media (max-width: 600px) { body { padding: 14px; } th, td { padding: 8px 10px; } }' +
    '</style>' +
    '</head><body>' +
    '<h2>Price List (Reference)</h2>' +
    '<div class="note-box">Rough US national-average painting costs - a starting point, not a fixed rule. Manage this list under PaintClarity &gt; Business.</div>' +
    '<div class="po-pl-wrap">' + tableHtml + '</div>' +
    '</body></html>';

  priceWindow.document.open();
  priceWindow.document.write(html);
  priceWindow.document.close();
}
