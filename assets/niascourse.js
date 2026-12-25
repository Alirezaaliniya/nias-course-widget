(function($) {
    'use strict';

    jQuery(document).ready(function($) {
        
//nias copy button
        $(".nsspotcopybtn").click(function(){
            var $temp = $("<input>");
            $("body").append($temp);
            $temp.val($(".nsspotlicense").text()).select();
            document.execCommand("copy");
            $temp.remove();
            $(this).text("کپی شد!").prop('disabled', true);
        });

        $(document).on('click', '.nscourse-section-title-elementory.cursor-pointer', function(event) {
            event.preventDefault();
            $(this).parent().toggleClass('active');
            $(this).next('.nspanel-group').slideToggle(300);
        });

        $(document).on('click', '.notif-row', function(event) {
            event.preventDefault();
            $(this).parent().toggleClass('active');
            $(this).next('.notif-content').slideToggle(300);
        });

    });
})(jQuery);
(function($) {
    'use strict';

    jQuery(document).ready(function($) {

        $(document).on('click', 'h5.nscourse-section-title.cursor-pointer', function(event) {
            event.preventDefault();
            $(this).parent().toggleClass('active');
            $(this).next('.nspanel-group').slideToggle(300);
        });

    });
})(jQuery);

// Delegation also covers widgets rendered after DOMContentLoaded.
document.addEventListener('click', function (event) {
    var heading = event.target.closest('.nscourse-panel-heading');
    if (!heading || event.target.closest('a,button,.nsdownload-button')) { return; }
    var content = heading.nextElementSibling;
    if (!content || !content.classList.contains('nspanel-content')) { return; }
    var open = content.classList.toggle('active');
    heading.classList.toggle('active', open);
    if (open) {
        if (window.NiasAudio) { window.NiasAudio.scan(content); }
        if (window.NiasPlayer) { window.NiasPlayer.scan(content); }
        content.style.maxHeight = content.scrollHeight + 'px';
    } else {
        content.style.maxHeight = content.scrollHeight + 'px';
        content.offsetHeight; // force reflow so transition from maxHeight:none animates smoothly
        content.style.maxHeight = '0';
    }
});
document.addEventListener('transitionend', function (event) {
    var panel = event.target;
    if (event.propertyName === 'max-height' && panel.matches('.nselementory-section .nspanel-content.active')) {
        panel.style.maxHeight = 'none';
    }
});
jQuery(document).ready(function($) {
    // باز و بسته کردن فصل‌ها
    // از بایند تفویض‌شده (delegated) استفاده می‌کنیم تا در ویرایشگر المنتور هم که
    // ویجت پس از آماده‌شدن صفحه و به‌صورت پویا رندر/بازرندر می‌شود، کار کند.
    $(document).on('click', '.toggle_section', function() {
        $(this).closest('.nias_course_section').find('.section_content').slideToggle();
        $(this).toggleClass('active');
    });

    // باز و بسته کردن دروس
    $(document).on('click', '.toggle_lesson', function(e) {
        // کلیک روی دکمه‌های پیش‌نمایش/دانلود (یا هر لینک دیگری) نباید
        // آکاردئون درس را باز/بسته کند؛ فقط بگذار خود لینک عمل کند.
        if ($(e.target).closest('a, .nias-preview-tag, .nsdownload-button').length) {
            return;
        }
        $(this).closest('.lesson_item').find('.lesson_content').slideToggle();
        $(this).toggleClass('active');

    });
    // مقداردهی Plyr برای ویدیو

});