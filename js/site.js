
(function(){
  document.querySelectorAll('[data-calc]').forEach(function(box){
    var w=box.querySelector('[data-calc-weight]'),km=box.querySelector('[data-calc-km]'),
        night=box.querySelector('[data-calc-night]'),sum=box.querySelector('[data-calc-sum]'),
        list=box.querySelector('[data-calc-breakdown]'),
        extras=box.querySelectorAll('[data-calc-extra]'),
        cranes=box.querySelectorAll('[data-calc-crane]'),
        dolliesCheck=box.querySelector('[data-calc-dollies-check]'),
        dolliesQty=box.querySelector('[data-calc-dollies-qty]'),
        locale=box.dataset.locale||'bg-BG',
        lblBase=box.dataset.labelBase||'Репатриране',lblDollies=box.dataset.labelDollies||'Помощни колички',
        lblMin=box.dataset.labelMin||'мин.',lblKm=box.dataset.labelKm||'км',
        lblLong=box.dataset.labelLong||'За дълги разстояния над 300 км се обадете — цената се договаря по телефона.';
    if(!w||!km||!sum)return;
    function fmt(n){var r=Math.round(n*100)/100;return r.toLocaleString(locale,{minimumFractionDigits:r%1?2:0,maximumFractionDigits:r%1?2:0})+' €';}
    function calc(){
      var opt=w.options[w.selectedIndex],rate=parseFloat(opt.dataset.rate),min=parseFloat(opt.dataset.min),
          d=Math.max(0,parseFloat(km.value)||0);
      if(d>300){
        sum.textContent='📞 0882 59 51 35';
        sum.classList.add('long');
        if(list){list.innerHTML='';var li=document.createElement('li');var a=document.createElement('span');a.textContent=lblLong;li.appendChild(a);list.appendChild(li);}
        return;
      }
      sum.classList.remove('long');
      var base=Math.max(d*2*rate,min);
      var rows=[[lblBase+': '+d+' '+lblKm+' × 2 × '+rate.toLocaleString(locale,{minimumFractionDigits:2,maximumFractionDigits:2})+' €/'+lblKm+(d*2*rate<min?' ('+lblMin+' '+fmt(min)+')':''),base]];
      var total=base;
      extras.forEach(function(cb){
        if(cb.checked){var p=parseFloat(cb.dataset.price)||0;total+=p;rows.push([cb.dataset.label,p]);}
      });
      cranes.forEach(function(r){
        if(r.checked){var p=parseFloat(r.dataset.price)||0;if(p>0){total+=p;rows.push([r.dataset.label,p]);}}
      });
      if(dolliesCheck&&dolliesCheck.checked){
        var q=Math.min(4,Math.max(1,parseInt(dolliesQty.value,10)||1));
        var dp=parseFloat(dolliesCheck.dataset.price)||30;
        total+=dp*q;rows.push([lblDollies+' × '+q,dp*q]);
      }
      if(night&&night.checked){
        var np=(parseFloat(night.dataset.percent)||30)/100;
        var surcharge=total*np;total+=surcharge;
        rows.push([box.dataset.labelNight||'Нощна тарифа +30%',surcharge]);
      }
      sum.textContent=fmt(total);
      if(list){
        list.innerHTML='';
        rows.forEach(function(row){
          var li=document.createElement('li');
          var a=document.createElement('span');a.textContent=row[0];
          var b=document.createElement('span');b.textContent=fmt(row[1]);
          li.appendChild(a);li.appendChild(b);list.appendChild(li);
        });
      }
    }
    [w,km,night].forEach(function(el){if(el){el.addEventListener('input',calc);el.addEventListener('change',calc);}});
    extras.forEach(function(cb){cb.addEventListener('change',calc);});
    cranes.forEach(function(r){r.addEventListener('change',calc);});
    if(dolliesCheck&&dolliesQty){
      dolliesCheck.addEventListener('change',function(){dolliesQty.disabled=!dolliesCheck.checked;calc();});
      dolliesQty.addEventListener('input',calc);
      dolliesQty.addEventListener('change',calc);
    }
    calc();
  });
  document.querySelectorAll('[data-send-location]').forEach(function(btn){
    btn.addEventListener('click',function(e){
      e.preventDefault();
      var label=btn.dataset.label||btn.textContent;
      if(!navigator.geolocation){alert(btn.dataset.nogps||'GPS is not supported. Call us.');return;}
      btn.textContent='📍 …';
      navigator.geolocation.getCurrentPosition(function(pos){
        var lat=pos.coords.latitude.toFixed(6),lon=pos.coords.longitude.toFixed(6);
        var text=(btn.dataset.sms||'I am here: ')+'https://www.google.com/maps?q='+lat+','+lon;
        var tel=document.querySelector('a[href^="tel:"]');
        var num=tel?tel.getAttribute('href').slice(4):'';
        window.location.href='sms:'+num+'?&body='+encodeURIComponent(text);
        btn.textContent=label;
      },function(){alert(btn.dataset.fail||'Location failed. Call us.');btn.textContent=label;},{timeout:10000});
    });
  });
})();
