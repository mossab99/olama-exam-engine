<?php
if (!defined('ABSPATH')) exit;
$catalog = Olama_Exam_Monitor::catalog();
$labels = array('school' => 'اختبارات المدرسة', 'acceptance' => 'قبول الموظفين', 'student_acceptance' => 'قبول الطلاب');
?>
<div class="wrap olama-exam-wrap" dir="rtl" lang="ar" id="oem" data-nonce="<?php echo esc_attr(wp_create_nonce('olama_exam_nonce')); ?>">
    <h1>المراقبة المباشرة</h1>
    <?php include OLAMA_EXAM_PATH . 'admin/views/school-exams-tabs.php'; ?>
    <section class="oem-bar">
        <label>الاختبار النشط
            <select id="oem-exam">
                <?php foreach ($catalog as $type => $items): if (!$items) continue; ?>
                    <optgroup label="<?php echo esc_attr($labels[$type]); ?>">
                    <?php foreach ($items as $exam): ?>
                        <option value="<?php echo esc_attr($type . ':' . $exam->id); ?>"><?php echo esc_html($exam->title . ' · #' . $exam->id); ?></option>
                    <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </label>
        <span id="oem-sync" role="status">جارٍ الاتصال…</span>
        <button type="button" class="button" id="oem-refresh">تحديث الآن</button>
    </section>
    <div id="oem-error" role="alert" hidden></div>
    <div id="oem-cards" aria-label="ملخص الحضور"></div>
    <section class="oem-panel">
        <div class="oem-bar">
            <h2>الحضور والتقدم</h2>
            <input type="search" id="oem-search" placeholder="بحث بالاسم" aria-label="بحث بالاسم">
            <select id="oem-filter" aria-label="حالة المحاولة">
                <option value="">جميع الحالات</option>
                <option value="attention">تحتاج متابعة</option>
                <option value="online">متصل</option>
                <option value="away">انقطع التواصل</option>
                <option value="issue">مشكلة حفظ</option>
                <option value="expired">انتهى الوقت</option>
                <option value="submitted">تم التسليم</option>
                <option value="absent">لم يبدأ</option>
            </select>
        </div>
        <div class="oem-scroll">
            <table>
                <thead><tr><th>الطالب / المتقدم</th><th>الحالة</th><th>التقدم</th><th>آخر اتصال</th><th>آخر حفظ</th><th>المتبقي</th><th>الإجراءات</th></tr></thead>
                <tbody id="oem-body"></tbody>
            </table>
        </div>
        <p>تُحدّث القائمة كل ١٥ ثانية. يعني انقطاع التواصل غياب إشارة المتصفح لأكثر من ٩٠ ثانية. يعرض التقدم عدد الإجابات في المتصفح، ويظهر عدد الإجابات المحفوظة عند اختلافه.</p>
        <p>إعادة الفتح متاحة للمحاولة الأخيرة في الاختبارات المدرسية المؤقتة ضمن فترة الاختبار وقبل إظهار النتائج أو تصحيح المقالات. تُحفظ الإجابات ويُعاد احتساب الدرجة بعد التسليم.</p>
    </section>
    <dialog id="oem-dialog" aria-labelledby="oem-title">
        <form id="oem-form">
            <h2 id="oem-title"></h2>
            <div id="oem-info"></div>
            <label id="oem-duration">الدقائق <input type="number" id="oem-minutes" min="1" max="180" required value="5"></label>
            <p id="oem-message" role="alert"></p>
            <div class="oem-buttons">
                <button class="button button-primary" id="oem-apply">تأكيد</button>
                <button class="button" type="button" id="oem-close">إغلاق</button>
            </div>
        </form>
    </dialog>
</div>
