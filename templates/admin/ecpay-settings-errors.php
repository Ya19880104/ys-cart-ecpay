<?php
/** Shared error-message snapshot for the rebuilt settings view; legacy view remains byte-identical. */
defined( 'ABSPATH' ) || exit;

return [
		'invalid_logistics_source'           => __( '物流設定選項無效，請重新選擇後儲存。設定未變更。', 'ys-cart-ecpay' ),
		'unsupported_payment_mode'            => __( '所選的交易模式本外掛尚未支援，設定未變更。目前僅支援「一般支付（導轉）」。', 'ys-cart-ecpay' ),
		'invalid_home_credential_family'      => __( '「黑貓／郵局宅配使用」的選項無效，設定沒有變更。請重新選擇後再儲存一次。', 'ys-cart-ecpay' ),
		'secret_encrypt_failed'               => __( '金鑰沒有加密成功，這次沒有儲存，設定沒有變更。請重新輸入金鑰後再儲存一次；還是一樣時，請先更新 YS CART。', 'ys-cart-ecpay' ),
		'settings_crash_repair_requires_full_credentials' => __( '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次。', 'ys-cart-ecpay' ),
		'settings_crash_repair_requires_api_tab' => __( '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來儲存這一頁。', 'ys-cart-ecpay' ),
		'provider_lifecycle_commit_failed_rolled_back' => __( '綠界的啟用狀態沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。', 'ys-cart-ecpay' ),
		'provider_lifecycle_rollback_failed' => __( '綠界的啟用狀態沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再核對綠界的啟用狀態。', 'ys-cart-ecpay' ),
		'method_lifecycle_commit_failed_rolled_back' => __( '付款方式或物流方式的變更沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。', 'ys-cart-ecpay' ),
		'method_lifecycle_rollback_failed' => __( '付款方式或物流方式的變更沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來核對這一頁的設定。', 'ys-cart-ecpay' ),
		'settings_maintenance_lock_unavailable' => __( '這次沒有儲存，設定沒有變更：另一個設定儲存，或綠界作業（建單、查詢、回呼、列印）正在使用這些設定。請重新整理頁面後再儲存一次。', 'ys-cart-ecpay' ),
		'settings_state_read_failed'          => __( '這次沒有讀到目前的綠界設定，所以沒有儲存，設定沒有變更。請重新整理頁面後再儲存一次。', 'ys-cart-ecpay' ),
		'payment_list_malformed'              => __( '付款方式清單的資料格式不正確，綠界的金流方式設定目前不能儲存。請先到「金流設置」頁重新勾選需要的付款方式並儲存，再回來設定這一頁。', 'ys-cart-ecpay' ),
		'payment_list_read_failed'            => __( '這次沒有讀到付款方式清單，綠界的金流方式設定目前不能儲存。請重新整理頁面，這則提示不再出現後再儲存一次。', 'ys-cart-ecpay' ),
		'settings_commit_failed_rolled_back'  => __( '設定沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。', 'ys-cart-ecpay' ),
		'signer_gate_rollback_failed'         => __( '設定沒有全部寫入，也沒有全部還原成儲存前的內容，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組憑證，再儲存一次。', 'ys-cart-ecpay' ),
	];
