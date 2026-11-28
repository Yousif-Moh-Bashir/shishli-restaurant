# نشر رفع تقارير الكاشير بصيغة XLSX

هذا دليل التنفيذ بعد الموافقة. يبدأ الإصدار من صورتي `app` و`finance-web` العاملتين. يُستخدم معرّف كل صورة وتطابق ملفات App المرجعية لتثبيت أساس البناء. لا تفترض أن وسم صورة App يطابق الإصدار السابق لأعمال SEO.

## قبل التنفيذ

- استخدم `/usr/local/sbin/shishli-compose` من `/opt/shishli`. اعرض الخدمات ووسوم الصور ومعرّفاتها وترتيب ملفات Compose من وسوم الحاويات. سجّل حالة إعداد SEO الفعلية واحفظ نسخ إعداد التشغيل في مجلد خاص. افحص أن App لا يربط مسارات ملفات التصحيح أو الترحيلات من المضيف.
- طابق ملف `app-before.sha256` مع ملفات الحاوية الفعلية. توقّف إذا اختلف ملف أو ظهر ملف جديد من التصحيح مسبقًا بمحتوى مختلف. طابق امتدادات PHP `dom` و`zip` و`mbstring` و`bcmath` و`intl`، وراجع حد PHP والوكيل لرفع XLSX حتى 4 MiB مع هامش لطلب multipart. تحقّق من أن تنسيق سجلات الوكيل لا يطبع ترويسة `X-Cashier-Upload-Key`.
- تحقق عبر `SHOW GRANTS` من أن مستخدم التشغيل الحالي يملك `SELECT, INSERT, UPDATE` على مخطط أرباح الأصناف، وقراءة أعمدة التصنيفات المسموح بها فقط من المخطط الرئيسي. افحص أن القراءة من جداول الإيرادات والمصروفات والمشتريات بحساب أرباح الأصناف مرفوضة. راجع غياب صلاحيات الكتابة على المخطط الرئيسي من المنح الفعلية، بما فيها الأدوار الممنوحة. يستخدم الترحيل حساب الترحيلات المخصص فقط، مع قفله مجددًا بعد التنفيذ وفق إجراء التشغيل الحالي.
- استخدم معرف بريد حساب إسناد داخلي جديد من دور «رفع تقارير الكاشير فقط»، وفرعًا محددًا. اضبط `FINANCE_CASHIER_UPLOAD_EMAIL` على App. يبقى `ITEM_PROFIT_DB_HOST` و`ITEM_PROFIT_DB_PORT` و`ITEM_PROFIT_DB_DATABASE` و`ITEM_PROFIT_DB_USERNAME` و`ITEM_PROFIT_DB_PASSWORD` من إعداد الإنتاج الحالي. يولّد المدير مفتاح الرفع لاحقًا من الواجهة. لا توضع مفاتيح رفع أو كلمات مرور أو بيانات معاينة في Git أو الصورة.

## أوامر التحضير والتبديل

تفترض الأوامر Bash بصفة root على الخادم بعد الموافقة. ثبّت الحزمة المفحوصة في مسار دائم خاص، واضبط `release_dir`. يجب أن تحتوي على `app-before.sha256` وسياقي بناء `app/` و`finance-web/` و`SHA256SUMS`.

```bash
cd /opt/shishli
dc=/usr/local/sbin/shishli-compose
release_dir=/opt/shishli/releases/cashier-xlsx
(cd "$release_dir" && sha256sum -c --strict SHA256SUMS)
app_id=$("$dc" ps -q app)
web_id=$("$dc" ps -q finance-web)
test -n "$app_id" && test -n "$web_id"
app_base=$(docker inspect -f '{{.Image}}' "$app_id")
web_base=$(docker inspect -f '{{.Image}}' "$web_id")
docker exec -i "$app_id" sh -ec 'cd /var/www/html; sha256sum -c' < "$release_dir/app-before.sha256"
docker exec -i "$app_id" sh -ec 'cd /var/www/html; while IFS= read -r path; do test ! -e "$path" && test ! -L "$path" || exit 1; done' < "$release_dir/app-new-files.txt"
docker exec "$app_id" php -r 'foreach (["dom","zip","mbstring","bcmath","intl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR,"Missing $e\n"); exit(1); } }'
tag=$(cat "$release_dir/commit.txt" | cut -c1-12)
docker tag "$app_base" "shishli-cashier-app:base-$tag"
docker tag "$web_base" "shishli-cashier-finance-web:base-$tag"
docker build --network none --pull=false --build-arg "BASE_IMAGE=shishli-cashier-app:base-$tag" -t "shishli-cashier-app:$tag" "$release_dir/app"
docker build --network none --pull=false --build-arg "BASE_IMAGE=shishli-cashier-finance-web:base-$tag" -t "shishli-cashier-finance-web:$tag" "$release_dir/finance-web"
```

أضف `release.yaml` إلى نهاية سلسلة Compose الحالية مع صورة App الجديدة ومتغير `FINANCE_CASHIER_UPLOAD_EMAIL` وصورة Finance Web الجديدة. راجع فرق التهيئة الفعلية بصورة آمنة قبل التنفيذ. الفرق المقبول هو هاتان الصورتان ومتغير الإسناد فقط. احفظ أمر التشغيل الحالي بصلاحية `700` لأن التراجع يحتاج نسخته الأصلية.

```yaml
services:
  app:
    image: shishli-cashier-app:<commit12>
    environment:
      FINANCE_CASHIER_UPLOAD_EMAIL: <dedicated-production-account>
  finance-web:
    image: shishli-cashier-finance-web:<commit12>
```

حدّد `override="$release_dir/release.yaml"` وتحقق من الأمر `"$dc" -f "$override" config --quiet`. بعد فحص حساب الترحيل والمخطط الفعلي، نفّذ الآتي. اسم حساب الترحيل في المثال هو الاسم المستخدم في الدليل السابق. استعمل الأسرار الموجودة في مخزن التشغيل.

```bash
override="$release_dir/release.yaml"
"$dc" -f "$override" config --quiet
read -rsp 'Item profits migration password: ' CASHIER_MIGRATION_PASSWORD
export CASHIER_MIGRATION_PASSWORD
"$dc" -f "$override" run --rm --no-deps -T --entrypoint sh \
  -e CASHIER_MIGRATION_PASSWORD -e APP_CONFIG_CACHE=/tmp/cashier-migrate-config.php app -ec '
    export ITEM_PROFIT_DB_USERNAME=item_profit_migrator ITEM_PROFIT_DB_PASSWORD="$CASHIER_MIGRATION_PASSWORD"
    unset CASHIER_MIGRATION_PASSWORD
    php artisan migrate --database=item_profits --path=database/item-profits --force
  '
unset CASHIER_MIGRATION_PASSWORD
"$dc" -f "$override" run --rm --no-deps -T --entrypoint php app artisan db:seed --class=ItemProfitPermissionsSeeder --force
"$dc" -f "$override" up -d --no-deps --no-build --pull never --wait app
"$dc" -f "$override" exec -T nginx nginx -t
"$dc" -f "$override" exec -T nginx nginx -s reload
"$dc" -f "$override" up -d --no-deps --no-build --pull never --wait finance-web
```

أوقف الخطوات عند أول إخفاق. التغييرات الإضافية تخص جداول `item_profit_*` فقط. يشغّل الأمر تعريفات دور وصلاحيات القسم من `ItemProfitPermissionsSeeder`، وتبقى بيانات Finance الحالية دون ترحيل. تُستبدل حاويتا App وFinance Web فقط. يُعاد تحميل Nginx للموقع الرئيسي لالتقاط عنوان FastCGI بعد جاهزية App. لا تُستبدل حاويات Nginx أو MySQL أو Redis أو Queue أو Scheduler.

بعد نجاح الفحوص واعتماد الإصدار، ثبّت طبقة Compose الأخيرة بصورة دائمة وفق آلية إدارة `shishli-compose` الحالية وبصلاحية `700`. قارن بصمة `config --format json` قبل التثبيت وبعده على إعداد المرشح، وتحقق من تسجيل مسار الاستعادة. يجب أن يستدعي التشغيل الدائم الأداة الأصلية ويمرّر إليها طبقة هذا الإصدار في النهاية.

## فحوص ما بعد النشر

1. افحص `/up` في الموقع الرئيسي، وحالة Nginx وPHP-FPM، وتأكد من بقاء إعداد SEO ومعرّفات الخدمات التي لا تُستبدل. افحص مسارات Finance وطلبات القراءة المصرّح بها للإيرادات والمصروفات والمشتريات والتقارير المالية.
2. تحقق من وصول صفحة `/item-profits/upload` دون جلسة، ومن أن API يرفض الرفع دون مفتاح. سجّل حساب الإسناد عن طريق إدارة Finance من دور الرفع فقط والفرع المعتمد. اختبر أن بيانات الإدارة تتطلب المصادقة.
3. من `/item-profits/upload-link` أصدر رابط إنتاج للفرع. افتحه في نافذة خاصة، وارفع ملف تحقق مخوّلًا دون اعتماده على حسابات الإنتاج. افحص المسودة، الأسماء، الكميات، الوحدات، وتكرار الرفع. اختبر تجديد الرابط ورفض المفتاح السابق، وإلغاء الرابط التجريبي قبل إصدار رابط التشغيل.
4. افحص عرض المراجعة على الهاتف، وحسابات المسودة في الإدارة، وإبقاء الاعتماد محميًا. أجرِ اختبار اعتماد كامل ببيانات مخصّصة في الحاضنة المعزولة قبل نشر الإنتاج.

## التراجع

إذا فشلت الجاهزية أو فحوص المالية بعد التبديل، ألغِ رابط الرفع إن أمكن، واستعد أمر التشغيل الأصلي إذا تم تثبيت طبقته الدائمة. باستخدام إعداد Compose الأصلي ووسمَي التراجع المحفوظين، أعد تشغيل App وFinance Web فقط باستخدام `up -d --no-deps --no-build --pull never --wait` مع طبقة تراجع أخيرة تحدد وسمي الصور الأصلية. افحص معرّفات الصور، ثم نفّذ `nginx -t` وإعادة التحميل للخدمة الرئيسية بعد جاهزية App. تُترك الترحيلات الإضافية والبيانات ووحدات التخزين في مكانها. أعد فحوص الصحة والمالية بعد الاستعادة.
