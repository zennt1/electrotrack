document.addEventListener('DOMContentLoaded',()=>{
 const side=document.getElementById('sidebar'),toggle=document.getElementById('menuToggle');
 if(toggle&&side) toggle.addEventListener('click',()=>side.classList.toggle('open'));
 const search=document.getElementById('globalSearch');
 if(search) search.addEventListener('keydown',e=>{if(e.key==='Enter'&&search.value.trim()) window.location='/electrotrack/serials/?q='+encodeURIComponent(search.value.trim());});
 document.querySelectorAll('[data-select-all]').forEach(master=>master.addEventListener('change',()=>{document.querySelectorAll('[data-row-select=\"'+master.dataset.selectAll+'\"]').forEach(box=>box.checked=master.checked);}));
 document.querySelectorAll('[data-confirm]').forEach(el=>el.addEventListener('click',e=>{if(!confirm(el.dataset.confirm))e.preventDefault();}));
 document.querySelectorAll('[data-toggle-password]').forEach(btn=>btn.addEventListener('click',()=>{
   const input=document.getElementById(btn.dataset.togglePassword); if(!input) return;
   const show=input.type==='password'; input.type=show?'text':'password';
   const icon=btn.querySelector('i'); if(icon) icon.className=show?'bi bi-eye-slash':'bi bi-eye';
   btn.setAttribute('aria-label',show?'Hide password':'Show password');
 }));
 document.querySelectorAll('.server-invalid').forEach(input=>{input.classList.add('input-invalid','field-shake'); input.addEventListener('input',()=>input.classList.remove('input-invalid','field-shake'));});
 document.querySelectorAll('form[data-animate-form]').forEach(form=>form.addEventListener('submit',e=>{
   if(!form.checkValidity()) { e.preventDefault(); form.classList.remove('form-shake'); void form.offsetWidth; form.classList.add('form-shake');
     form.querySelectorAll(':invalid').forEach(input=>{input.classList.add('input-invalid'); input.addEventListener('input',()=>input.classList.remove('input-invalid'),{once:true});});
   } else { const btn=form.querySelector('[type="submit"],button:not([type])'); if(btn){btn.classList.add('button-loading');btn.disabled=true;} }
 }));
 document.querySelectorAll('.success-toast').forEach(el=>{el.classList.add('toast-show');setTimeout(()=>el.classList.add('toast-hide'),3600);});
});