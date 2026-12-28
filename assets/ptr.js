/* Pull to refresh for phones and tablets: pull the page down from the very top and let go to reload.
   Made for the site opened from the home screen, where there is no browser refresh button. */
(function(){
  if(!("ontouchstart" in window)||window.__rwdPtr)return;window.__rwdPtr=1;
  var NEED=78,MAX=130,y0=null,x0=0,pull=0,on=false,busy=false,el=null,ring=null,C=2*Math.PI*9;
  function top(){return (window.pageYOffset||document.documentElement.scrollTop||0)<=0;}
  function inScroller(t){for(;t&&t!==document.body&&t.nodeType===1;t=t.parentNode){var s=getComputedStyle(t);if(/(auto|scroll)/.test(s.overflowY)&&t.scrollHeight>t.clientHeight+1&&t.scrollTop>0)return true;}return false;}
  function make(){if(el)return;el=document.createElement("div");el.setAttribute("aria-hidden","true");
    el.style.cssText="position:fixed;left:50%;top:env(safe-area-inset-top,0px);z-index:2147483000;width:36px;height:36px;margin-left:-18px;display:flex;align-items:center;justify-content:center;border-radius:50%;background:var(--bg,#F2EFEA);border:1px solid var(--line-strong,#B9B3A8);color:var(--ink,#161616);opacity:0;transform:translateY(-44px);pointer-events:none;will-change:transform,opacity";
    el.innerHTML='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"><circle cx="12" cy="12" r="9" stroke-dasharray="'+C.toFixed(2)+'" stroke-dashoffset="'+C.toFixed(2)+'" transform="rotate(-90 12 12)"/></svg>';
    ring=el.querySelector("circle");document.body.appendChild(el);
    var st=document.createElement("style");st.textContent="@keyframes rwdPtrSpin{to{transform:rotate(360deg)}}";document.head.appendChild(st);}
  function draw(p,anim){make();var k=Math.min(1,p/NEED),safe=0;try{safe=parseFloat(getComputedStyle(document.documentElement).getPropertyValue("--sat"))||0;}catch(e){}
    el.style.transition=anim?"transform .25s ease,opacity .25s ease":"none";
    el.style.opacity=p>4?String(Math.min(1,p/30)):"0";
    el.style.transform="translateY("+(Math.min(p,MAX)*0.62-44+safe).toFixed(1)+"px)";
    ring.style.strokeDashoffset=(C*(1-k*0.92)).toFixed(2);el.style.borderColor=k>=1?"var(--ink,#161616)":"var(--line-strong,#B9B3A8)";}
  addEventListener("touchstart",function(e){if(busy||e.touches.length!==1||!top()||inScroller(e.target)){y0=null;return;}
    var t=e.target;if(t.closest&&t.closest("input,textarea,select,[contenteditable]")){y0=null;return;}
    y0=e.touches[0].clientY;x0=e.touches[0].clientX;pull=0;on=false;},{passive:true});
  addEventListener("touchmove",function(e){if(y0===null||busy)return;var dy=e.touches[0].clientY-y0,dx=e.touches[0].clientX-x0;
    if(!on){if(dy<8||Math.abs(dx)>dy||!top()){if(dy<-4||Math.abs(dx)>12)y0=null;return;}on=true;}
    pull=Math.max(0,dy-8);if(e.cancelable)e.preventDefault();draw(pull,false);},{passive:false});
  function end(){if(y0===null)return;y0=null;if(!on)return;on=false;
    if(pull>=NEED){busy=true;draw(NEED,true);el.querySelector("svg").style.animation="rwdPtrSpin .8s linear infinite";ring.style.strokeDashoffset=(C*0.3).toFixed(2);
      setTimeout(function(){location.reload();},180);}
    else draw(0,true);pull=0;}
  addEventListener("touchend",end,{passive:true});addEventListener("touchcancel",function(){if(y0!==null){pull=0;end();}},{passive:true});
})();
