
(function(){
  document.querySelectorAll('[data-calc]').forEach(function(box){
    var w=box.querySelector('[data-calc-weight]'),km=box.querySelector('[data-calc-km]'),
        night=box.querySelector('[data-calc-night]'),sum=box.querySelector('[data-calc-sum]'),
        f=box.querySelector('[data-calc-formula]'),locale=box.dataset.locale||'bg-BG';
    function fmt(n,d){return n.toLocaleString(locale,{minimumFractionDigits:d||0,maximumFractionDigits:d||0});}
    function calc(){
      var opt=w.options[w.selectedIndex],rate=parseFloat(opt.dataset.rate),min=parseFloat(opt.dataset.min),
          d=Math.max(0,parseFloat(km.value)||0),mult=night.checked?1.3:1;
      var total=Math.max(d*2*rate,min)*mult;
      sum.textContent=fmt(Math.round(total*100)/100,total%1?2:0)+' €';
      f.textContent=d+' km × 2 × '+fmt(rate,2)+' €/km'+(d*2*rate<min?' · min '+fmt(min)+' €':'')+(night.checked?' · +30%':'');
    }
    [w,km,night].forEach(function(el){el.addEventListener('input',calc);el.addEventListener('change',calc);});
    calc();
  });
  document.querySelectorAll('[data-send-location]').forEach(function(btn){
    btn.addEventListener('click',function(e){
      e.preventDefault();
      var label=btn.dataset.label||btn.textContent;
      if(!navigator.geolocation){alert(btn.dataset.nogps||'GPS is not supported. Call 0882 59 51 35.');return;}
      btn.textContent='📍 …';
      navigator.geolocation.getCurrentPosition(function(pos){
        var lat=pos.coords.latitude.toFixed(6),lon=pos.coords.longitude.toFixed(6);
        var text=(btn.dataset.sms||'I am here: ')+'https://www.google.com/maps?q='+lat+','+lon;
        window.location.href='sms:+359882595135?&body='+encodeURIComponent(text);
        btn.textContent=label;
      },function(){alert(btn.dataset.fail||'Location failed. Call 0882 59 51 35.');btn.textContent=label;},{timeout:10000});
    });
  });
})();
