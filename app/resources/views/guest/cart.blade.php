@extends('layouts.cafe')
@section('title', 'Giỏ hàng · An Nam Cafe')
@section('content')
<div class="qr-shell">
    <div class="qr-topbar"><div class="qr-brand"><img class="qr-brand-logo" src="{{ asset('an-nam-logo.svg') }}" alt="" width="42" height="42"><span><strong>An Nam Café</strong><small>Gọi món tại bàn</small></span></div><span class="table-badge">{{ $table->name }}</span></div>
    <div class="qr-container cart-container">
        @if($table->is_demo)<div class="demo-banner"><strong>Trải nghiệm mẫu</strong><span>Menu nhập theo tài liệu bạn cung cấp. Hãy kiểm tra giá trước khi sử dụng để bán hàng. Đơn thử sẽ vào màn hình quầy.</span></div>@endif
        <a class="back-to-menu" href="{{ route('qr.menu', $table->qr_token) }}">← Tiếp tục chọn món</a>
        <span class="eyebrow">BƯỚC 02 / 03</span><h1>Kiểm tra giỏ hàng</h1><p class="cart-intro">Xem lại món trước khi gửi cho nhân viên tại quầy.</p>
        <div class="qr-steps"><span>01 <b>Chọn món</b></span><span class="current">02 <b>Kiểm tra giỏ</b></span><span>03 <b>Chờ xác nhận</b></span></div>
        <div id="cart-items" class="cart-items"></div>
        <div id="cart-empty" class="qr-empty" hidden><span>☕</span><strong>Giỏ hàng đang trống</strong><p>Hãy chọn món từ menu trước khi gửi.</p><a href="{{ route('qr.menu', $table->qr_token) }}">Xem menu</a></div>
        <form id="checkout-form" method="post" action="/qr/{{ $table->qr_token }}/order" class="checkout-panel">
            @csrf
            <input type="hidden" name="request_key" id="request-key">
            <div id="order-lines"></div>
            <div class="checkout-line"><span>Tạm tính</span><strong id="checkout-total">0 ₫</strong></div>
            <p>Giá cuối cùng sẽ được kiểm tra lại trước khi nhân viên xác nhận.</p>
            <button type="submit">Gửi món cho nhân viên</button>
            <small>Thanh toán tại quầy sau khi dùng món.</small>
        </form>
    </div>
</div>
<script>
const storageKey='an-nam-cart:{{ $table->qr_token }}';
const products=@json($products);
const productMap=new Map(products.map(product=>[String(product.id),product]));
const sizes=@json($sizes);
const toppings=@json($toppings);
const money=value=>new Intl.NumberFormat('vi-VN').format(value)+' ₫';
const readCart=()=>{try{return JSON.parse(sessionStorage.getItem(storageKey)||'{}')}catch{return{}}};
function saveCart(cart){sessionStorage.setItem(storageKey,JSON.stringify(cart));renderCart()}
function validLine(key,line){
    const [id,sizeId,toppingPart]=key.split(':'),toppingIds=(toppingPart||'').split(',').filter(Boolean);
    const product=productMap.get(id),size=sizeId?(sizes[id]||[]).find(item=>String(item.id)===sizeId):null;
    const quantity=Number(line.quantity),selectedToppings=toppingIds.map(toppingId=>(toppings[id]||[]).find(item=>String(item.id)===toppingId));
    if(!product||!Number.isInteger(quantity)||quantity<1||quantity>20||(sizeId&&!size)||(!sizeId&&(sizes[id]||[]).length)||selectedToppings.some(item=>!item))return null;
    return{id,sizeId,toppingIds,product,size,quantity,selectedToppings};
}
function renderCart(){
    const cart=readCart(),container=document.getElementById('cart-items');container.replaceChildren();let total=0,count=0,changed=false;
    for(const [key,line] of Object.entries(cart)){const valid=validLine(key,line);if(!valid){delete cart[key];changed=true;continue}const{product,size,quantity,selectedToppings}=valid;const unitPrice=Number(size?.price??product.price)+selectedToppings.reduce((sum,item)=>sum+Number(item.price),0);count+=quantity;total+=unitPrice*quantity;
        const row=document.createElement('article');row.className='cart-item';
        const left=document.createElement('div');left.className='cart-item-main';
        const name=document.createElement('strong');name.textContent=product.name+(size?' · '+size.name:'');left.append(name);
        if(selectedToppings.length){const extras=document.createElement('span');extras.textContent='Topping: '+selectedToppings.map(item=>item.name).join(', ');left.append(extras)}
        const price=document.createElement('span');price.textContent=money(unitPrice)+' / ly';left.append(price);
        const note=document.createElement('input');note.type='text';note.maxLength=300;note.placeholder='Ghi chú: ít đá, ít ngọt...';note.value=line.note||'';note.setAttribute('aria-label','Ghi chú cho '+product.name+(size?' size '+size.name:''));note.addEventListener('input',()=>{const current=readCart();if(current[key]){current[key].note=note.value;sessionStorage.setItem(storageKey,JSON.stringify(current))}});left.append(note);
        const right=document.createElement('div');right.className='cart-item-side';
        const subtotal=document.createElement('strong');subtotal.textContent=money(unitPrice*quantity);right.append(subtotal);
        const controls=document.createElement('div');controls.className='qty-controls';
        for(const [symbol,delta] of [['−',-1],['+',1]]){const button=document.createElement('button');button.type='button';button.textContent=symbol;button.setAttribute('aria-label',(delta<0?'Giảm ':'Tăng ')+product.name);button.addEventListener('click',()=>{const current=readCart();const next=Number(current[key]?.quantity||0)+delta;if(next<=0)delete current[key];else if(next<=20)current[key].quantity=next;saveCart(current)});controls.append(button);if(delta<0){const amount=document.createElement('span');amount.textContent=quantity;controls.append(amount)}}right.append(controls);row.append(left,right);container.append(row)
    }
    if(changed)sessionStorage.setItem(storageKey,JSON.stringify(cart));
    document.getElementById('cart-empty').hidden=!!count;document.getElementById('checkout-form').hidden=!count;document.getElementById('checkout-total').textContent=money(total);
}
document.getElementById('checkout-form').addEventListener('submit',event=>{const cart=readCart(),box=document.getElementById('order-lines');box.replaceChildren();let index=0;for(const [cartKey,line] of Object.entries(cart)){const valid=validLine(cartKey,line);if(!valid)continue;const{id,sizeId,toppingIds}=valid;const fields={product_id:id,quantity:line.quantity,note:line.note||''};if(sizeId)fields.size_id=sizeId;for(const [key,value] of Object.entries(fields)){const input=document.createElement('input');input.type='hidden';input.name='items['+index+']['+key+']';input.value=value;box.append(input)}toppingIds.forEach((toppingId,toppingIndex)=>{const input=document.createElement('input');input.type='hidden';input.name='items['+index+'][topping_ids]['+toppingIndex+']';input.value=toppingId;box.append(input)});index++}if(!index){event.preventDefault();renderCart();return}const key=document.getElementById('request-key');if(!key.value)key.value=crypto.randomUUID();event.currentTarget.querySelector('button[type=submit]').disabled=true});
renderCart();
</script>
@endsection
