# Navigation SDK / Maps SDK Google : classes chargées par réflexion et par le code natif, à conserver après R8
-keep class com.google.android.libraries.navigation.** { *; }
-keep class com.google.android.libraries.mapsplatform.** { *; }
-keep class com.google.android.gms.maps.** { *; }
-keep class com.google.maps.flutter.navigation.** { *; }
-dontwarn com.google.android.libraries.navigation.**
-dontwarn com.google.android.libraries.mapsplatform.**
# Cause des arrêts v130 (rapports TECNO Android 13/16) : R8 renommait et déplaçait des classes internes du SDK
# (« IllegalAccessException … navigation.internal.anr.k is not accessible from r54 »). Pas de renommage ni de déplacement de paquet.
-dontobfuscate
-keepattributes *Annotation*,Signature,InnerClasses,EnclosingMethod,Exceptions
-keep class com.google.android.gms.** { *; }
-keep class com.google.protobuf.** { *; }
