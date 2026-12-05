// main.js - interactions for OTS preview full site
document.addEventListener('DOMContentLoaded', ()=>{

  // The home page photos have their own controls (index.php): they move only when asked.

  // The menu button and the "About" dropdown are handled in header.php, which is
  // on every page. (Handling them here too made each tap open and then close them.)

  // simple lightbox for gallery images (delegated)
  document.querySelectorAll('.gallery-grid img').forEach(img=>{
    img.addEventListener('click', ()=>{
      const src = img.getAttribute('src');
      const light = document.createElement('div');
      light.style.position='fixed'; light.style.inset=0; light.style.background='rgba(0,0,0,0.85)'; light.style.display='flex';
      light.style.alignItems='center'; light.style.justifyContent='center'; light.style.zIndex=9999;
      const im = document.createElement('img'); im.src=src; im.style.maxWidth='90%'; im.style.maxHeight='90%'; im.style.borderRadius='8px';
      light.appendChild(im);
      light.addEventListener('click', ()=> document.body.removeChild(light));
      document.body.appendChild(light);
    });
  });

});
