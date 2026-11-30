# نشر شيشلي من GitHub عبر Git وDocker

هذه خطة تنفيذ يدوي بعد نجاح فحوص GitHub وموافقة المشغّل. مسار المصدر المعتمد هو `Yousif-Moh-Bashir/shishli-restaurant` ثم `origin/master` ثم نقطة الإنتاج الحالية `/opt/shishli`. تعمل ملفات البيئة والمنح وإعدادات التشغيل المحلية من مواضعها الحالية. تُبنى الصور على VPS من Git، ويُمنع الاعتماد على الحزم المحلية في الإصدار التالي.

## تحضير VPS بعد الموافقة

أوامر Bash أدناه تُنفّذ يدويًا. راجع التعديلات المحلية أولًا. إذا كان checkout متسخًا أو اختلف مصدره أو كانت له تعديلات تشغيلية ضمن ملفات متتبعة، توقّف وراجعها دون `reset` أو `clean`. استخدم مفتاح Deploy للقراءة فقط إذا احتاج المستودع إلى مصادقة.

```bash
set -euo pipefail
cd /opt/shishli
git remote get-url origin
git status --short
test -z "$(git status --porcelain)"
git fetch --prune origin
approved='<approved-full-master-SHA>'
git merge-base --is-ancestor "$approved" origin/master
git switch --detach "$approved"
test "$(git rev-parse HEAD)" = "$approved"
dc=/usr/local/sbin/shishli-compose
sudo "$dc" config --services
sudo "$dc" config --images
sudo "$dc" ps
```

طابق السلسلة الفعلية المسجلة في Preflight مع أمر التشغيل. احتفظ بالطبقات الثماني الحالية وأضف طبقة Git في النهاية. احفظ صورة كل من App وFinance Web بمعرّفها الفعلي ووسم تراجع، واحفظ نسخة من أمر التشغيل بصلاحية `700` داخل مجلد حالة خاص خارج checkout. راجع الربط الحالي لقالب HTML وملف الثقة الخاص بالطباعة، وإعدادات قواعد البيانات و`SEO_PRERENDER`. لا تطبع `compose config` الكامل في سجل عام.

```bash
tag=${approved:0:12}
app_id=$(sudo "$dc" ps -q app)
finance_id=$(sudo "$dc" ps -q finance-web)
test -n "$app_id" && test -n "$finance_id"
sudo docker tag "$(sudo docker inspect -f '{{.Image}}' "$app_id")" "shishli-app:rollback-$tag"
sudo docker tag "$(sudo docker inspect -f '{{.Image}}' "$finance_id")" "shishli-finance-web:rollback-$tag"
```

أنشئ طبقة Compose خاصة بالإصدار بعد المراجعة. اضبط متغير الإسناد بحساب الإنتاج، واترك جميع إعدادات الاتصال ومفاتيح الرفع خارج Git.

```yaml
services:
  app:
    image: shishli-app:git-<commit12>
    environment:
      FINANCE_CASHIER_UPLOAD_EMAIL: <dedicated-production-account>
  finance-web:
    image: shishli-finance-web:git-<commit12>
```

استخدم `override` بالمسار المطلق لهذه الطبقة. تحقّق من أن سياق البناء المحلول هو `/opt/shishli` ومن أن App يستخدم `docker/php/Dockerfile` بهدف `production` وأن Finance Web يستخدم `docker/nginx/finance.Dockerfile`. قارِن Compose قبل التبديل، واسمح بتغيير هاتين الصورتين ومتغير الإسناد فقط. تحقّق من أن أثر بناء App على موقع المطعم يطابق قالب HTML الحالي وأن صور العمال الحالية تظل متوافقة.

```bash
sudo "$dc" -f "$override" config --quiet
sudo "$dc" -f "$override" build app finance-web
```

افحص امتدادات PHP-FPM وملفات OCR وحقوق قراءة أصول Finance في الصورتين قبل التبديل. افحص حالة الترحيلات على اتصال `item_profits`، ثم شغّل الترحيلين الإضافيين المراجعين فقط باستخدام مستخدم الترحيل المخصص. فعّل حساب الترحيل مؤقتًا وأعد قفله وفق إجراء التشغيل الحالي. استخدم موضع الأسرار المعتمد ولا تضع كلمة المرور في سطر الأوامر أو ملفات Git.

```bash
sudo "$dc" -f "$override" run --rm --no-deps -T --entrypoint php app artisan migrate:status --database=item_profits --path=database/item-profits
# بعد التحقق من المخطط وفتح حساب الترحيل مؤقتًا:
read -rsp 'Item profits migration password: ' CASHIER_MIGRATION_PASSWORD
export CASHIER_MIGRATION_PASSWORD
sudo --preserve-env=CASHIER_MIGRATION_PASSWORD "$dc" -f "$override" run --rm --no-deps -T \
  --entrypoint sh -e CASHIER_MIGRATION_PASSWORD -e APP_CONFIG_CACHE=/tmp/cashier-migrate-config.php app -ec '
    test "$ITEM_PROFIT_DB_DATABASE" = shishli_item_profits
    export ITEM_PROFIT_DB_USERNAME=item_profit_migrator ITEM_PROFIT_DB_PASSWORD="$CASHIER_MIGRATION_PASSWORD"
    unset CASHIER_MIGRATION_PASSWORD
    php artisan migrate --database=item_profits --force \
      --path=database/item-profits/2026_11_27_120000_add_cashier_workbook_metadata.php \
      --path=database/item-profits/2026_11_28_120000_create_cashier_upload_links.php
  '
unset CASHIER_MIGRATION_PASSWORD
# أعد قفل حساب الترحيل بالإجراء المعتمد قبل التبديل.
sudo "$dc" -f "$override" run --rm --no-deps -T --entrypoint php app artisan db:seed --class=ItemProfitPermissionsSeeder --force
sudo "$dc" -f "$override" up -d --no-deps --no-build --pull never --wait app
sudo "$dc" -f "$override" exec -T nginx nginx -t
sudo "$dc" -f "$override" exec -T nginx nginx -s reload
sudo "$dc" -f "$override" up -d --no-deps --no-build --pull never --wait finance-web
```

يعرض `migrate:status` الحالة فقط. راجع أن المعلّق محصور في ملفَي المستورد وروابط الكاشير من الحزمة الحالية. يخص Seed تعريفات دور وصلاحيات أرباح الأصناف فقط. يظل Nginx الرئيسي في الحاوية نفسها ويُعاد تحميله بعد جاهزية App. تبقى MySQL وRedis وQueue وScheduler على صورها الحالية إذا تطابقت شروط التوافق.

افحص الموقع و`/up` والمنيو وصفحات SEO، وواجهات Finance المحمية للإيرادات والمصروفات والمشتريات والتقارير. افحص أرباح الأصناف والرفع دون جلسة ورفض الطلب دون المفتاح وتجديد الرابط، مع ملف تحقق مخوّل وعدم اعتماده ضمن الأرباح الحقيقية. بعد نجاح الفحوص، ثبّت طبقة الإصدار في أمر التشغيل الدائم، وتحقق من ترتيب الطبقات وبصمة الإعداد الفعلي.

## التراجع

ألغِ رابط الرفع التجريبي إن أمكن. استعد أمر التشغيل السابق وملفات Compose الأصلية. استخدم طبقة تراجع أخيرة تحدد وسمي `rollback-<commit12>` الصادرين من معرّفَي الصورتين الأصليتين. أعد فقط App وFinance Web عبر `up -d --no-deps --no-build --pull never --wait`، وافحص Nginx الرئيسي ثم أعد تحميله بعد جاهزية App. تحقّق من معرّفات الصور و`SEO_PRERENDER` وفحوص المالية. تبقى الترحيلات الإضافية والبيانات ووحدات التخزين في مكانها.

```yaml
services:
  app:
    image: shishli-app:rollback-<commit12>
  finance-web:
    image: shishli-finance-web:rollback-<commit12>
```

```bash
sudo "$dc" -f "$rollback_override" up -d --no-deps --no-build --pull never --wait app
sudo "$dc" -f "$rollback_override" exec -T nginx nginx -t
sudo "$dc" -f "$rollback_override" exec -T nginx nginx -s reload
sudo "$dc" -f "$rollback_override" up -d --no-deps --no-build --pull never --wait finance-web
```
