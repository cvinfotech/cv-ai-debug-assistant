jQuery(document).ready(function($) {
    $('.cv-ask-ai').on('click', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var errorMsg = $btn.data('error');
        var $wrapper = $('#ai-response-wrapper');
        var $text = $('#ai-text');

        $btn.text('Wait...').prop('disabled', true);
        $wrapper.fadeIn();
        $text.html('AI is analyzing the logs for CV Infotech...');

        $.ajax({
            url: cvAiDebug.ajax_url,
            type: 'POST',
            data: {
                action: 'cv_explain_error',
                error_msg: errorMsg,
                nonce: cvAiDebug.nonce
            },
            success: function(res) {
                if (res.success) {
                    $text.html(res.data.replace(/\n/g, '<br>'));
                    $('html, body').animate({ scrollTop: $wrapper.offset().top - 100 }, 500);
                } else {
                    $text.html('<span style="color:red;">Error: ' + res.data + '</span>');
                }
            },
            error: function() {
                $text.html('<span style="color:red;">Server Connection Error.</span>');
            },
            complete: function() {
                $btn.text('Ask AI').prop('disabled', false);
            }
        });
    });
});