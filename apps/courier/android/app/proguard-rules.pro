# Navigation SDK / Maps SDK Google : classes chargées par réflexion et par le code natif, à conserver après R8
-keep class com.google.android.libraries.navigation.** { *; }
-keep class com.google.android.libraries.mapsplatform.** { *; }
-keep class com.google.android.gms.maps.** { *; }
-keep class com.google.maps.flutter.navigation.** { *; }
-dontwarn com.google.android.libraries.navigation.**
-dontwarn com.google.android.libraries.mapsplatform.**
