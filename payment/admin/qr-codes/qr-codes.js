jQuery(document).ready(function () {
    if (pagenow != 'vipps_qr_code') return;

    function select_url_bit (which) {
        let all = jQuery('body.post-type-vipps_qr_code.wp-admin .url-section .url-options .url-option');
        let thisone  = jQuery('body.post-type-vipps_qr_code.wp-admin .url-section .url-options .url-option.' + which);
        all.removeClass('active');
        thisone.addClass('active');
        all.find('input,select').prop('required', false);
        thisone.find('input,select').prop('required', true);
    }

    jQuery('.url-section .link-selector .vipps_urltype').on('change', function () {
        select_url_bit(jQuery(this).val());
    });
    select_url_bit(jQuery('.url-section .link-selector .vipps_urltype:checked').val());

    const qr = document.getElementById('qrimage');
    if (!qr) return;

    function download(url, extension) {
        const link = document.createElement('a');
        link.href = url;
        link.target = '_blank';
        link.download = qr.dataset.filename + extension;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }

    const domUrl = window.URL || window.webkitURL || window;
    function svgUrl() {
        const blob = new Blob([qr.innerHTML], {type: 'image/svg+xml;charset=utf-8'});
        return domUrl.createObjectURL(blob);
    }

    jQuery('.qrimagedownloadbuttons .downloadsvg').click(function () {
        download(svgUrl(), '.svg');
    });

    jQuery('.qrimagedownloadbuttons .downloadpng').click(function () {
        const url = svgUrl();
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = qr.dataset.pngSize;
        const img = new Image();
        img.onload = function () {
            canvas.getContext('2d').drawImage(img, 0, 0);
            domUrl.revokeObjectURL(url);
            download(canvas.toDataURL('image/png').replace('image/png', 'image/octet-stream'), '.png');
        };
        img.src = url;
    });
});

jQuery(document).ready(function () {
  var unsynch = jQuery('#vipps_unsynchronized_qr_codes');
  if (unsynch.length > 0) {
      jQuery('#vipps_unsynchronized_qr_codes').dialog({
        dialogClass: 'wp-dialog',
        autoOpen: false,
        draggable: true,
        width: 'auto',
        modal: true,
        resizable: true,
        closeOnEscape: true,

        position: {
          my: "top+10%",
          at: "top",
          of: window,
          collision: 'fit'
        },

        open: function () {
          // close dialog by clicking the overlay behind it
          jQuery('.ui-widget-overlay').bind('click', function(){
            jQuery('#vipps_unsynchronized_qr_codes').dialog('close');
          })
        },
        create: function () {
          // style fix for WordPress admin
          jQuery('.ui-dialog-titlebar-close').addClass('ui-button');
        },
      });
      // bind a button or a link to open the dialog
      jQuery('a.open_unsynchronized_qr_codes').click(function(e) {
        e.preventDefault();
        jQuery('#vipps_unsynchronized_qr_codes').dialog('open');
      });
    }
});
